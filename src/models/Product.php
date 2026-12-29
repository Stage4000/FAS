<?php
/**
 * Product Model
 * Handles product data and database operations
 */

namespace FAS\Models;

require_once __DIR__.'/../utils/ReviewedProductFacts.php';
require_once __DIR__.'/../utils/StoreCategoryHierarchy.php';
require_once __DIR__.'/../utils/ProductSyncOwnership.php';

class Product
{
    private $db;
    private $mappingModel = null; // Cache for HomepageCategoryMapping model
    private static $freeShippingColumnEnsured = false;

    /**
     * Gift-specific keywords for category mapping (Priority 1)
     * These should be checked first to prevent brand names from overriding gift classification
     */
    private const GIFT_KEYWORDS = [
        'gift', 'apparel', 'clothing', 'shirt', 'hat', 'watch',
        'collectible', 'memorabilia', 'keychain', 'accessory'
    ];

    /**
     * Parts-specific category mappings (Priority 2)
     * Only checked if no gift keywords are found
     */
    private const PARTS_CATEGORY_MAPPINGS = [
        'motorcycle' => ['motorcycle', 'motorbike', 'bike', 'harley', 'honda', 'yamaha', 'kawasaki', 'suzuki', 'ducati', 'triumph'],
        'atv' => ['atv', 'utv', 'quad', 'four wheeler', 'side by side', 'polaris', 'can-am', 'arctic cat'],
        'boat' => ['boat', 'marine', 'watercraft', 'jet ski', 'outboard', 'inboard', 'yacht', 'fishing', 'nautical'],
        'automotive' => ['auto', 'automobile', 'car', 'ford', 'chevy', 'chevrolet', 'dodge', 'gmc']
    ];

    private const SEARCH_SYNONYMS = [
        'motorcycle' => ['motorbike', 'bike', 'cycle', 'cycles', 'moto'],
        'atv' => ['quad', 'four wheeler', '4 wheeler', 'four-wheeler', '4-wheeler'],
        'utv' => ['side by side', 'side-by-side', 'sxs'],
        'boat' => ['marine', 'watercraft'],
        'jet ski' => ['jetski', 'pwc', 'sea doo', 'sea-doo', 'seadoo'],
        'automotive' => ['auto', 'car', 'truck', 'vehicle'],
        'brake' => ['brakes', 'break'],
        'carburetor' => ['carb', 'carburator', 'carbuerator', 'carby'],
        'handlebar' => ['handlebars', 'bars'],
        'headlight' => ['head light', 'lamp'],
        'taillight' => ['tail light', 'tail lamp'],
        'exhaust' => ['muffler', 'pipe'],
    'wheel' => ['rim', 'tire', 'tyre'],
    'fairing' => ['faring', 'cowling', 'cowl', 'bodywork'],
    'windshield' => ['windscreen', 'screen'],
    'mirror' => ['mirrors'],
    'turn signal' => ['signal', 'blinker', 'indicator'],
    'clutch' => ['clutch lever', 'lever'],
    'starter' => ['starter motor'],
    'stator' => ['alternator', 'charging coil'],
    'regulator' => ['rectifier', 'voltage regulator', 'regulator rectifier'],
    'fork' => ['forks', 'front suspension'],
    'shock' => ['shocks', 'rear shock', 'suspension'],
    'foot peg' => ['footpeg', 'foot rest', 'footrest', 'peg'],
    'saddlebag' => ['bag', 'side bag', 'pannier'],
    'seat' => ['saddle'],
    'fuel tank' => ['gas tank', 'petrol tank', 'tank'],
    'gauge' => ['speedometer', 'tachometer', 'cluster'],
        'engine' => ['motor'],
        'transmission' => ['gearbox'],
        'fender' => ['mudguard'],
        'cover' => ['cowling', 'cowl'],
        'harley' => ['harly', 'harley davidson', 'harley-davidson', 'hd'],
        'yamaha' => ['yammaha', 'yami'],
        'kawasaki' => ['kawi', 'kawaski'],
        'suzuki' => ['suzki'],
        'honda' => ['hondaa'],
        'polaris' => ['polris'],
        'can-am' => ['can am', 'canam'],
    ];

    private const SEARCH_CORRECTIONS = [
        'break' => 'brake',
        'braks' => 'brake',
        'carburator' => 'carburetor',
        'carbuerator' => 'carburetor',
    'carberator' => 'carburetor',
    'faring' => 'fairing',
    'fairng' => 'fairing',
    'windshild' => 'windshield',
    'miror' => 'mirror',
    'blinkr' => 'blinker',
    'rectifer' => 'rectifier',
    'stater' => 'stator',
    'footpeg' => 'foot peg',
    'handlebars' => 'handlebar',
        'hedlight' => 'headlight',
        'tailight' => 'taillight',
        'taillite' => 'taillight',
        'exhuast' => 'exhaust',
        'muffeler' => 'muffler',
        'harlet' => 'harley',
        'harly' => 'harley',
        'yammaha' => 'yamaha',
        'kawaski' => 'kawasaki',
        'suzki' => 'suzuki',
        'polris' => 'polaris',
        'seadoo' => 'sea doo',
        'jetski' => 'jet ski',
    ];

    public function __construct($db)
    {
        $this->db = $db;
        $this->ensureFreeShippingColumn();
    }

    private function ensureFreeShippingColumn(): void
    {
        if (self::$freeShippingColumnEnsured) {
            return;
        }

        try {
            $result = $this->db->query("PRAGMA table_info(products)");
            $columns = $result ? $result->fetchAll(\PDO::FETCH_ASSOC) : [];
            $hasColumn = false;

            foreach ($columns as $column) {
                if (($column['name'] ?? '') === 'free_shipping') {
                    $hasColumn = true;
                    break;
                }
            }

            if (!$hasColumn) {
                $this->db->exec("ALTER TABLE products ADD COLUMN free_shipping INTEGER NOT NULL DEFAULT 0");
            }

            $this->db->exec("CREATE INDEX IF NOT EXISTS idx_products_free_shipping ON products(free_shipping)");
            self::$freeShippingColumnEnsured = true;
        } catch (\Throwable $e) {
            error_log('Product free shipping column check failed: ' . $e->getMessage());
        }
    }

    /**
     * Get database connection
     */
    public function getDb()
    {
        return $this->db;
    }

    /**
     * Get all products with pagination (public website - only visible and active)
     */
    public function getAll($page = 1, $perPage = 24, $category = null, $search = null, $manufacturer = null)
    {
        $manufacturerSql = \FAS\Utils\ReviewedProductFacts::identifierSql('manufacturer');
        $modelSql = \FAS\Utils\ReviewedProductFacts::identifierSql('model');
        $offset = ($page - 1) * $perPage;

        $sql = "SELECT * FROM products WHERE is_active = 1 AND show_on_website = 1";
        $params = [];

        if ($category) {
            $sql .= " AND LOWER(TRIM(category)) = LOWER(TRIM(?))";
            $params[] = $category;
        }

        if ($manufacturer) {
            $sql .= " AND LOWER(TRIM({$manufacturerSql})) = LOWER(TRIM(?))";
            $params[] = $manufacturer;
        }

    if ($search) {
    $searchTerms = $this->buildSqlSearchTerms($search);
    $searchClauses = [];
    foreach ($searchTerms as $searchTerm) {
    $searchClauses[] = "(name LIKE ? OR description LIKE ? OR sku LIKE ? OR {$manufacturerSql} LIKE ? OR {$modelSql} LIKE ? OR category LIKE ? OR ebay_store_cat1_name LIKE ? OR ebay_store_cat2_name LIKE ? OR ebay_store_cat3_name LIKE ?)";
    $likeTerm = "%{$searchTerm}%";
    $params = array_merge($params, array_fill(0, 9, $likeTerm));
    }
    if (!empty($searchClauses)) {
    $sql .= " AND (" . implode(' OR ', $searchClauses) . ")";
    }
    }

        $sql .= " ORDER BY created_at DESC LIMIT ? OFFSET ?";
        $params[] = $perPage;
        $params[] = $offset;

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Get all products for admin (includes hidden but excludes deleted)
     */
    public function getAllProducts($page = 1, $perPage = 20, $search = null, $sourceFilter = null, $visibilityFilter = null)
    {
        $offset = ($page - 1) * $perPage;

        $sql = "SELECT * FROM products WHERE is_active = 1";
        $params = [];

    if ($search) {
    $searchTerms = $this->buildSqlSearchTerms($search);
    $searchClauses = [];
    foreach ($searchTerms as $searchTerm) {
    $searchClauses[] = "(name LIKE ? OR description LIKE ? OR sku LIKE ? OR manufacturer LIKE ? OR model LIKE ? OR category LIKE ? OR ebay_store_cat1_name LIKE ? OR ebay_store_cat2_name LIKE ? OR ebay_store_cat3_name LIKE ?)";
    $likeTerm = "%{$searchTerm}%";
    $params = array_merge($params, array_fill(0, 9, $likeTerm));
    }
    if (!empty($searchClauses)) {
    $sql .= " AND (" . implode(' OR ', $searchClauses) . ")";
    }
    }

        if ($sourceFilter) {
            $sql .= " AND source = ?";
            $params[] = $sourceFilter;
        }

        if ($visibilityFilter === 'visible') {
            $sql .= " AND show_on_website = 1";
        } elseif ($visibilityFilter === 'hidden') {
            $sql .= " AND show_on_website = 0";
        }

        $sql .= " ORDER BY created_at DESC LIMIT ? OFFSET ?";
        $params[] = $perPage;
        $params[] = $offset;

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Get count of all products for admin (excludes deleted products)
     */
    public function getCountAll($search = null, $sourceFilter = null, $visibilityFilter = null)
    {
        $sql = "SELECT COUNT(*) as total FROM products WHERE is_active = 1";
        $params = [];

        if ($search) {
            $sql .= " AND (name LIKE ? OR description LIKE ? OR sku LIKE ?)";
            $searchTerm = "%{$search}%";
            $params[] = $searchTerm;
            $params[] = $searchTerm;
            $params[] = $searchTerm;
        }

        if ($sourceFilter) {
            $sql .= " AND source = ?";
            $params[] = $sourceFilter;
        }

        if ($visibilityFilter === 'visible') {
            $sql .= " AND show_on_website = 1";
        } elseif ($visibilityFilter === 'hidden') {
            $sql .= " AND show_on_website = 0";
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        $result = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $result['total'];
    }

    /**
     * Get active products for admin data-quality reporting.
     */
    public function getProductsForQualityAudit()
    {
        $stmt = $this->db->query(
            "SELECT * FROM products
             WHERE is_active = 1
             ORDER BY show_on_website ASC, updated_at DESC, created_at DESC"
        );

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Get total count of products (public website - only visible)
     */
    public function getCount($category = null, $search = null, $manufacturer = null)
    {
        $manufacturerSql = \FAS\Utils\ReviewedProductFacts::identifierSql('manufacturer');
        $sql = "SELECT COUNT(*) as total FROM products WHERE is_active = 1 AND show_on_website = 1";
        $params = [];

        if ($category) {
            $sql .= " AND LOWER(TRIM(category)) = LOWER(TRIM(?))";
            $params[] = $category;
        }

        if ($manufacturer) {
            $sql .= " AND LOWER(TRIM({$manufacturerSql})) = LOWER(TRIM(?))";
            $params[] = $manufacturer;
        }

        if ($search) {
            $sql .= " AND (name LIKE ? OR description LIKE ? OR sku LIKE ?)";
            $searchTerm = "%{$search}%";
            $params[] = $searchTerm;
            $params[] = $searchTerm;
            $params[] = $searchTerm;
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        $result = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $result['total'];
    }

    /**
     * Group makes by a derived case-insensitive key, keeping an existing label.
     * Imported identifiers and category IDs are never rewritten.
     */
    public function getManufacturers($includeHidden = false)
    {
        $manufacturerSql = \FAS\Utils\ReviewedProductFacts::identifierSql('manufacturer');
        $sql = "SELECT MIN(TRIM({$manufacturerSql})) AS manufacturer FROM products
                WHERE is_active = 1 AND {$manufacturerSql} IS NOT NULL AND TRIM({$manufacturerSql}) != '' ";
        if (!$includeHidden) {
            $sql .= "AND show_on_website = 1 ";
        }
        $sql .= "
                GROUP BY LOWER(TRIM({$manufacturerSql})) ORDER BY LOWER(manufacturer)";
        $stmt = $this->db->prepare($sql);
        $stmt->execute();

        $manufacturers = [];
        while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
            $manufacturers[] = $row['manufacturer'];
        }

        return $manufacturers;
    }

    /**
     * Get unique model names for storefront fitment filtering.
     */
    public function getModels($includeHidden = false, $manufacturer = null)
    {
        $manufacturerSql = \FAS\Utils\ReviewedProductFacts::identifierSql('manufacturer');
        $modelSql = \FAS\Utils\ReviewedProductFacts::identifierSql('model');
        $sql = "SELECT MIN(TRIM({$modelSql})) AS model FROM products
                WHERE is_active = 1 AND {$modelSql} IS NOT NULL AND TRIM({$modelSql}) != '' ";
        $params = [];

        if (!$includeHidden) {
            $sql .= "AND show_on_website = 1 ";
        }

        if ($manufacturer !== null && trim((string)$manufacturer) !== '') {
            $sql .= "AND LOWER(TRIM({$manufacturerSql})) = LOWER(TRIM(?)) ";
            $params[] = $manufacturer;
        }

        $sql .= "GROUP BY LOWER(TRIM({$modelSql})) ORDER BY LOWER(model)";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        $models = [];
        while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
            $models[] = $row['model'];
        }

        return $models;
    }

    /**
     * Get product by ID
     */
    public function getById($id, $includeInactive = false)
    {
        $sql = "SELECT * FROM products WHERE id = ?";
        if (!$includeInactive) {
            $sql .= " AND is_active = 1";
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$id]);

        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    /**
     * Get product by eBay item ID
     */
    public function getByEbayId($ebayItemId)
    {
        $sql = "SELECT * FROM products WHERE ebay_item_id = ?";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$ebayItemId]);

        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    /**
     * Create new product
     */
    public function create($data)
    {
        $sql = "INSERT INTO products (
            ebay_item_id, sku, name, description, price, sale_price, quantity, category,
            manufacturer, model, condition_name, weight, length, width, height, image_url, images, ebay_url, source, show_on_website, free_shipping,
            ebay_store_cat1_id, ebay_store_cat1_name, ebay_store_cat2_id, ebay_store_cat2_name, ebay_store_cat3_id, ebay_store_cat3_name
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";

        $stmt = $this->db->prepare($sql);
        $result = $stmt->execute([
            $data['ebay_item_id'] ?? null,
            $data['sku'] ?? null,
            $data['name'],
            $data['description'] ?? null,
            $data['price'],
            $data['sale_price'] ?? null,
            $data['quantity'] ?? 1,
            $data['category'] ?? null,
            $data['manufacturer'] ?? null,
            $data['model'] ?? null,
            $data['condition_name'] ?? null,
            $data['weight'] ?? null,
            $data['length'] ?? null,
            $data['width'] ?? null,
            $data['height'] ?? null,
            $data['image_url'] ?? null,
            isset($data['images']) ? json_encode($data['images']) : null,
            $data['ebay_url'] ?? null,
            $data['source'] ?? 'manual',
            isset($data['show_on_website']) ? $data['show_on_website'] : 1,
            isset($data['free_shipping']) ? (int)$data['free_shipping'] : 0,
            $data['ebay_store_cat1_id'] ?? null,
            $data['ebay_store_cat1_name'] ?? null,
            $data['ebay_store_cat2_id'] ?? null,
            $data['ebay_store_cat2_name'] ?? null,
            $data['ebay_store_cat3_id'] ?? null,
            $data['ebay_store_cat3_name'] ?? null
        ]);

        if ($result) {
            return $this->db->lastInsertId();
        }

        return false;
    }

    /**
     * Update product
     */
    public function update($id, $data)
    {
        return $this->writeProductUpdate($id, $data, false);
    }

    /** Existing uninstalled stores retain their original model behavior.
     * A partial pricing migration never authorizes a mutation. Read-only
     * catalog calls may still display the existing explicit cents column. */
    private function hasWebsiteOverrideColumn():bool
    {
        if ($this->db->getAttribute(\PDO::ATTR_DRIVER_NAME)!=='sqlite') return false;
        foreach ($this->db->query('PRAGMA main.table_info(products)')->fetchAll(\PDO::FETCH_ASSOC) as $column) {
            if ($column['name']==='website_override_cents') return true;
        }
        return false;
    }
    private function websitePricingReady():bool
    {
        if ($this->db->getAttribute(\PDO::ATTR_DRIVER_NAME)!=='sqlite') return false;
        if (!$this->hasWebsiteOverrideColumn() && !$this->db->query("SELECT 1 FROM main.sqlite_master WHERE name IN ('website_price_source','website_price_history','website_price_meta') LIMIT 1")->fetchColumn()) return false;
        require_once __DIR__.'/../utils/WebsitePrice.php';
        return \FAS\Utils\WebsitePrice::installed($this->db);
    }

    private function writeProductUpdate($id, $data, bool $fromEbay)
    {
        $ready = $this->websitePricingReady();
        $ownTransaction = $fromEbay && $ready && !$this->db->inTransaction();
        if ($ownTransaction) $this->db->beginTransaction();
        try {
            if ($fromEbay && $ready) {
                $this->db->exec('UPDATE website_price_meta SET version=version WHERE id=1');
                $data = \FAS\Utils\WebsitePrice::sync($this->db, (int)$id, $data);
            } elseif (!$fromEbay && $ready) {
                $current = $this->getById($id, true);
                if ($current && !empty($current['ebay_item_id'])) {
                    foreach (['price','sale_price'] as $field) {
                        if (array_key_exists($field,$data) && (float)($data[$field] ?? 0) !== (float)($current[$field] ?? 0)) {
                            throw new \DomainException('Use the separate website price controls for imported products.');
                        }
                        unset($data[$field]);
                    }
                }
            }
            $result = $this->writeProductFields($id, $data, $fromEbay);
            if ($ownTransaction && !$this->db->commit()) throw new \RuntimeException('Price sync commit unconfirmed.');
            return $result;
        } catch (\Throwable $e) {
            if ($ownTransaction && $this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function writeProductFields($id, $data, bool $fromEbay)
    {
        $ownershipReady = $fromEbay ? \FAS\Utils\ProductSyncOwnership::installed($this->db) : false;
        if ($fromEbay && !$ownershipReady) {
            // A missing migration must not silently permit destructive text imports.
            unset($data['name'], $data['description']);
            error_log('Product sync preserved website title/description: ownership storage is not initialized.');
        }
        $fields = [];
        $params = [];

        $allowedFields = [
            'sku', 'name', 'description', 'price', 'sale_price', 'quantity', 'category',
            'manufacturer', 'model', 'condition_name', 'weight', 'length', 'width', 'height',
            'image_url', 'images', 'ebay_url', 'source', 'show_on_website', 'free_shipping',
            'ebay_store_cat1_id', 'ebay_store_cat1_name', 'ebay_store_cat2_id', 'ebay_store_cat2_name',
            'ebay_store_cat3_id', 'ebay_store_cat3_name'
        ];

        foreach ($allowedFields as $field) {
            if (array_key_exists($field, $data)) {
                $fields[] = $fromEbay && in_array($field, ['name', 'description'], true)
                    ? "{$field} = CASE WHEN EXISTS (SELECT 1 FROM product_sync_ownership o WHERE o.product_id = products.id AND o.field = '{$field}' AND o.local_owned = 1) THEN {$field} ELSE ? END"
                    : "{$field} = ?";
                if ($field === 'images' && is_array($data[$field])) {
                    $params[] = json_encode($data[$field]);
                } else {
                    $params[] = $data[$field];
                }
            }
        }

        if (empty($fields)) {
            return false;
        }

        $params[] = $id;
        $sql = "UPDATE products SET " . implode(', ', $fields) . " WHERE id = ?";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount() > 0;
    }

    /**
     * Toggle website visibility
     */
    public function toggleWebsiteVisibility($id)
    {
        $sql = "UPDATE products SET show_on_website = CASE WHEN show_on_website = 1 THEN 0 ELSE 1 END WHERE id = ?";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$id]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Toggle product-level free shipping flag
     */
    public function toggleFreeShipping($id)
    {
        $sql = "UPDATE products SET free_shipping = CASE WHEN free_shipping = 1 THEN 0 ELSE 1 END WHERE id = ?";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$id]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Bulk update selected active products for admin maintenance actions.
     */
    public function bulkUpdateProducts(array $ids, array $updates, bool $onlyMissingShipping = false): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function ($id) {
            return $id > 0;
        })));

        if (empty($ids)) {
            return 0;
        }

        $allowedFields = [
            'show_on_website',
            'free_shipping',
            'category',
            'manufacturer',
            'model',
            'weight',
            'length',
            'width',
            'height',
        ];
        $shippingFields = ['weight', 'length', 'width', 'height'];
        $setClauses = [];
        $params = [];

        foreach ($updates as $field => $value) {
            if (!in_array($field, $allowedFields, true)) {
                continue;
            }

            if ($onlyMissingShipping && in_array($field, $shippingFields, true)) {
                $setClauses[] = "{$field} = CASE WHEN {$field} IS NULL OR {$field} <= 0 THEN ? ELSE {$field} END";
            } else {
                $setClauses[] = "{$field} = ?";
            }

            $params[] = $value;
        }

        if (empty($setClauses)) {
            return 0;
        }

        $idPlaceholders = implode(',', array_fill(0, count($ids), '?'));
        $sql = "UPDATE products SET " . implode(', ', $setClauses) . " WHERE is_active = 1 AND id IN ({$idPlaceholders})";
        $stmt = $this->db->prepare($sql);
        $stmt->execute(array_merge($params, $ids));

        return $stmt->rowCount();
    }

    /**
     * Find old active inventory and return promotion recommendations.
     */
    public function getStaleInventoryRecommendations(int $minimumAgeDays = 90, int $limit = 100, string $visibilityFilter = 'visible'): array
    {
        $minimumAgeDays = max(1, min(1000, $minimumAgeDays));
        $limit = max(1, min(500, $limit));
        $driver = $this->db->getAttribute(\PDO::ATTR_DRIVER_NAME);
        $isSqlite = $driver === 'sqlite';
        $nowExpression = $isSqlite ? "datetime('now')" : 'NOW()';
        $createdExpression = "COALESCE(NULLIF(p.created_at, ''), {$nowExpression})";
        $updatedExpression = "COALESCE(NULLIF(p.updated_at, ''), p.created_at, {$nowExpression})";
        $daysListedExpression = $isSqlite
            ? "CAST((julianday({$nowExpression}) - julianday({$createdExpression})) AS INTEGER)"
            : "DATEDIFF({$nowExpression}, {$createdExpression})";
        $daysSinceUpdateExpression = $isSqlite
            ? "CAST((julianday({$nowExpression}) - julianday({$updatedExpression})) AS INTEGER)"
            : "DATEDIFF({$nowExpression}, {$updatedExpression})";
        $staleCutoffExpression = $isSqlite
            ? "datetime('now', '-{$minimumAgeDays} days')"
            : "DATE_SUB(NOW(), INTERVAL {$minimumAgeDays} DAY)";

        $salesJoin = "LEFT JOIN (SELECT product_id, 0 AS units_sold, NULL AS last_order_at FROM products WHERE 1 = 0) sales ON sales.product_id = p.id";
        if ($this->tableExists('orders') && $this->tableExists('order_items')) {
            $salesJoin = "
                LEFT JOIN (
                    SELECT
                        oi.product_id,
                        SUM(oi.quantity) AS units_sold,
                        MAX(o.created_at) AS last_order_at
                    FROM order_items oi
                    INNER JOIN orders o ON o.id = oi.order_id
                    WHERE (
                        o.payment_status IN ('completed', 'paid', 'approved')
                        OR o.order_status IN ('paid', 'processing', 'completed', 'shipped')
                    )
                    GROUP BY oi.product_id
                ) sales ON sales.product_id = p.id
            ";
        }

        $analyticsJoin = "LEFT JOIN (SELECT id AS product_id, 0 AS views_30, 0 AS views_90, 0 AS carts_90, NULL AS last_engagement_at FROM products WHERE 1 = 0) activity ON activity.product_id = p.id";
        if ($this->tableExists('analytics_events')) {
            $thirtyDayCutoff = $isSqlite ? "datetime('now', '-30 days')" : "DATE_SUB(NOW(), INTERVAL 30 DAY)";
            $ninetyDayCutoff = $isSqlite ? "datetime('now', '-90 days')" : "DATE_SUB(NOW(), INTERVAL 90 DAY)";
            $productIdCastExpression = $isSqlite ? 'CAST(product_id AS INTEGER)' : 'CAST(product_id AS UNSIGNED)';
            $analyticsJoin = "
                LEFT JOIN (
                    SELECT
                        {$productIdCastExpression} AS product_id,
                        SUM(CASE WHEN event_type IN ('product_view', 'product_viewed') AND created_at >= {$thirtyDayCutoff} THEN 1 ELSE 0 END) AS views_30,
                        SUM(CASE WHEN event_type IN ('product_view', 'product_viewed') AND created_at >= {$ninetyDayCutoff} THEN 1 ELSE 0 END) AS views_90,
                        SUM(CASE WHEN event_type = 'add_to_cart' AND created_at >= {$ninetyDayCutoff} THEN 1 ELSE 0 END) AS carts_90,
                        MAX(created_at) AS last_engagement_at
                    FROM analytics_events
                    WHERE product_id IS NOT NULL AND product_id != ''
                    GROUP BY {$productIdCastExpression}
                ) activity ON activity.product_id = p.id
            ";
        }

        $visibilitySql = '';
        if ($visibilityFilter === 'visible') {
            $visibilitySql = 'AND p.show_on_website = 1';
        } elseif ($visibilityFilter === 'hidden') {
            $visibilitySql = 'AND p.show_on_website = 0';
        }

        $sql = "
            SELECT
                p.*,
                {$daysListedExpression} AS days_listed,
                {$daysSinceUpdateExpression} AS days_since_update,
                COALESCE(sales.units_sold, 0) AS units_sold,
                sales.last_order_at,
                COALESCE(activity.views_30, 0) AS views_30,
                COALESCE(activity.views_90, 0) AS views_90,
                COALESCE(activity.carts_90, 0) AS carts_90,
                activity.last_engagement_at
            FROM products p
            {$salesJoin}
            {$analyticsJoin}
            WHERE p.is_active = 1
              AND COALESCE(p.quantity, 0) > 0
              {$visibilitySql}
              AND {$createdExpression} <= {$staleCutoffExpression}
            ORDER BY days_listed DESC, COALESCE(activity.views_90, 0) DESC, p.price DESC
            LIMIT {$limit}
        ";

        $stmt = $this->db->prepare($sql);
        $stmt->execute();
        $products = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return array_map(function ($product) {
            return $this->addStaleInventoryRecommendation($product);
        }, $products);
    }

    /**
     * Apply per-product sale prices generated by stale inventory recommendations.
     */
    public function applySalePrices(array $salePricesById): int
    {
        $normalized = [];
        foreach ($salePricesById as $id => $salePrice) {
            $productId = (int)$id;
            $salePrice = round((float)$salePrice, 2);
            if ($productId > 0 && $salePrice > 0) {
                $normalized[$productId] = $salePrice;
            }
        }

        if (empty($normalized)) {
            return 0;
        }

        $driver = $this->db->getAttribute(\PDO::ATTR_DRIVER_NAME);
        $timestampExpression = $driver === 'sqlite' ? "datetime('now')" : 'CURRENT_TIMESTAMP';
        $select = $this->db->prepare("SELECT id, price FROM products WHERE id = ? AND is_active = 1");
        $overrideGuard = $this->websitePricingReady() ? ' AND website_override_cents IS NULL' : '';
        $update = $this->db->prepare("UPDATE products SET sale_price = ?, updated_at = {$timestampExpression} WHERE id = ? AND is_active = 1{$overrideGuard}");
        $updated = 0;

        $this->db->beginTransaction();
        try {
            foreach ($normalized as $productId => $salePrice) {
                $select->execute([$productId]);
                $product = $select->fetch(\PDO::FETCH_ASSOC);
                $price = $product ? (float)$product['price'] : 0.0;

                if (!$product || $price <= 0 || $salePrice >= $price) {
                    continue;
                }

                $update->execute([$salePrice, $productId]);
                $updated += $update->rowCount();
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        return $updated;
    }

    private function addStaleInventoryRecommendation(array $product): array
    {
        $daysListed = max(0, (int)($product['days_listed'] ?? 0));
        $views30 = max(0, (int)($product['views_30'] ?? 0));
        $views90 = max(0, (int)($product['views_90'] ?? 0));
        $carts90 = max(0, (int)($product['carts_90'] ?? 0));
        $unitsSold = max(0, (int)($product['units_sold'] ?? 0));
        $price = (float)($product['price'] ?? 0);
        $salePrice = !empty($product['sale_price']) ? (float)$product['sale_price'] : null;
        $currentDiscount = ($salePrice !== null && $salePrice > 0 && $salePrice < $price && $price > 0)
            ? (int)round((1 - ($salePrice / $price)) * 100)
            : 0;

        $recommendedDiscount = 5;
        $priority = 'Watch';
        $priorityClass = 'secondary';
        $recommendationType = 'Coupon Campaign';
        $reason = 'Older active listing with no recent completed sale signal.';

        if ($daysListed >= 365) {
            $recommendedDiscount = 25;
            $priority = 'Critical';
            $priorityClass = 'danger';
            $recommendationType = 'Clearance Markdown';
            $reason = 'Listing is over a year old; direct markdown is the clearest action.';
        } elseif ($daysListed >= 180) {
            $recommendedDiscount = 20;
            $priority = 'High';
            $priorityClass = 'warning';
            $recommendationType = 'Markdown + Coupon';
            $reason = 'Listing is over 180 days old and should be pushed with a stronger offer.';
        } elseif ($daysListed >= 120) {
            $recommendedDiscount = 15;
            $priority = 'Medium';
            $priorityClass = 'primary';
            $recommendationType = 'Short Coupon Campaign';
            $reason = 'Listing is aging into stale inventory; use a limited campaign before deeper markdown.';
        } elseif ($daysListed >= 90) {
            $recommendedDiscount = 10;
            $priority = 'Medium';
            $priorityClass = 'info';
            $recommendationType = 'Coupon Campaign';
            $reason = 'Listing is older than 90 days; test a modest conversion incentive.';
        }

        if ($views30 >= 10 && $carts90 === 0) {
            $recommendedDiscount = max($recommendedDiscount, 12);
            $recommendationType = 'Offer Test';
            $reason = 'Product gets views but few cart signals; test a visible offer or refresh price.';
        }

        if ($carts90 > 0 && $unitsSold === 0) {
            $recommendedDiscount = max($recommendedDiscount, 15);
            $recommendationType = 'Abandoned-Cart Coupon';
            $reason = 'Shoppers added this item to cart without sale completion; coupon campaign is appropriate.';
        }

        if ($views90 === 0 && $daysListed >= 120) {
            $recommendationType = 'Refresh + Markdown';
            $reason = 'No recent product-view signal; refresh merchandising and pair with markdown.';
        }

        if ($currentDiscount >= $recommendedDiscount && $currentDiscount > 0) {
            $recommendationType = 'Promote Existing Markdown';
            $reason = 'Current sale price already meets or beats the recommended markdown.';
        }

        $effectiveDiscount = max($recommendedDiscount, $currentDiscount);
        $recommendedSalePrice = $price > 0 ? round($price * (1 - ($effectiveDiscount / 100)), 2) : 0.0;
        $campaignCode = 'OLDSTOCK' . max(5, min(30, $effectiveDiscount));
        $score = $daysListed + ($carts90 * 15) + min(100, $views90) - ($unitsSold * 30);

        $product['current_discount_percent'] = $currentDiscount;
        $product['recommended_discount_percent'] = $effectiveDiscount;
        $product['recommended_sale_price'] = $recommendedSalePrice;
        $product['recommendation_type'] = $recommendationType;
        $product['recommendation_reason'] = $reason;
        $product['priority_label'] = $priority;
        $product['priority_class'] = $priorityClass;
        $product['campaign_code'] = $campaignCode;
        $product['stale_score'] = max(0, $score);

        return $product;
    }

    private function tableExists(string $table): bool
    {
        try {
            $driver = $this->db->getAttribute(\PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $stmt = $this->db->prepare("SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?");
                $stmt->execute([$table]);
                return (bool)$stmt->fetchColumn();
            }

            $stmt = $this->db->prepare("SHOW TABLES LIKE ?");
            $stmt->execute([$table]);
            return (bool)$stmt->fetchColumn();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Delete product (soft delete)
     */
    public function delete($id)
    {
        $sql = "UPDATE products SET is_active = 0 WHERE id = ?";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$id]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Remove product from active inventory by eBay item ID.
     * Used when an item is sold/ended on eBay.
     */
    public function removeByEbayId($ebayItemId)
    {
        $sql = "UPDATE products SET is_active = 0, show_on_website = 0 WHERE ebay_item_id = ? AND is_active = 1";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$ebayItemId]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Hide product from website by eBay item ID.
     *
     * @deprecated Sold/ended eBay items should use removeByEbayId().
     */
    public function hideByEbayId($ebayItemId)
    {
        return $this->removeByEbayId($ebayItemId);
    }

    /**
     * Remove active hidden products from inventory.
     *
     * This is intentionally a soft delete to keep order history, analytics,
     * and admin audit data intact.
     */
    public function purgeHiddenProducts(?string $sourceFilter = null): int
    {
        $sql = "UPDATE products SET is_active = 0 WHERE is_active = 1 AND show_on_website = 0";
        $params = [];

        if ($sourceFilter !== null && trim($sourceFilter) !== '') {
            $sql .= " AND source = ?";
            $params[] = trim($sourceFilter);
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount();
    }

    /**
     * Map eBay category to local category
     * Maps eBay category names/IDs to our categories: motorcycle, atv, boat, automotive, gifts
     */
    private function mapEbayCategory($ebayCategoryName, $ebayCategoryId, $itemTitle, $ebayCat1Name = null)
    {
        // Default category - use 'other' as true fallback instead of 'automotive'
        $category = 'other';

        // Priority 0: Check database mappings for eBay store category (level 1)
        // This takes highest priority if configured
        if (!empty($ebayCat1Name)) {
            try {
                // Lazy load and cache the mapping model
                if ($this->mappingModel === null) {
                    require_once __DIR__ . '/HomepageCategoryMapping.php';
                    $this->mappingModel = new HomepageCategoryMapping($this->db);
                }
                $mappedCategory = $this->mappingModel->getHomepageCategoryForEbayCategory($ebayCat1Name);

                if ($mappedCategory) {
                    return $mappedCategory;
                }
            } catch (\Exception $e) {
                // If table doesn't exist or there's an error, fall back to hardcoded logic
                error_log("Homepage category mapping error: " . $e->getMessage());
            }
        }

        // Convert to lowercase for case-insensitive matching
        $categoryName = strtolower($ebayCategoryName ?? '');
        $title = strtolower($itemTitle ?? '');

        // Priority 1: Check for gift-specific keywords first (highest priority)
        // These should override vehicle brand names (e.g., "Harley Davidson shirt" is a gift, not a motorcycle part)
        foreach (self::GIFT_KEYWORDS as $keyword) {
            if (strpos($categoryName, $keyword) !== false || strpos($title, $keyword) !== false) {
                return 'gifts';
            }
        }

        // Priority 2: Check for parts-specific categories (motorcycle, ATV, boat, automotive)
        foreach (self::PARTS_CATEGORY_MAPPINGS as $localCategory => $keywords) {
            foreach ($keywords as $keyword) {
                if (strpos($categoryName, $keyword) !== false || strpos($title, $keyword) !== false) {
                    return $localCategory;
                }
            }
        }

        return $category;
    }

    /**
     * Extract full 3-level eBay store category hierarchy
     * Returns array with category IDs and names for all 3 levels
     *
     * @param int|null $storeCategoryId Primary store category ID from eBay
     * @param int|null $storeCategory2Id Secondary store category ID from eBay
     * @param \FAS\Integrations\EbayAPI|null $ebayAPI EbayAPI instance
     * @return array Array with cat1_id, cat1_name, cat2_id, cat2_name, cat3_id, cat3_name
     */
    private function extractStoreCategoryHierarchy($storeCategoryId, $storeCategory2Id, $ebayAPI)
    {
        $hierarchy = [
            'cat1_id' => null,
            'cat1_name' => null,
            'cat2_id' => null,
            'cat2_name' => null,
            'cat3_id' => null,
            'cat3_name' => null
        ];

        if (!$ebayAPI || !$storeCategoryId) {
            if (!$ebayAPI) {
                error_log("[Category Extraction] No EbayAPI instance provided");
            }
            if (!$storeCategoryId) {
                error_log("[Category Extraction] No store_category_id provided (store_category_id: " . var_export($storeCategoryId, true) . ", store_category2_id: " . var_export($storeCategory2Id, true) . ")");
            }
            return $hierarchy;
        }

        // Get all store categories (cached in EbayAPI)
        // This calls eBay GetStore API
        $storeCategories = $ebayAPI->getStoreCategories();
        if (empty($storeCategories)) {
            if ($storeCategories === null) {
                error_log("[Category Extraction] getStoreCategories() returned NULL - API/token issue");
            } else {
                error_log("[Category Extraction] getStoreCategories() returned empty array - no categories in store");
            }
            return $hierarchy;
        }

        error_log("[Category Extraction] Retrieved " . count($storeCategories) . " store categories from eBay");

        // Look up the category by ID
        if (!isset($storeCategories[$storeCategoryId])) {
            error_log("[Category Extraction] Primary category ID $storeCategoryId not found in store categories");
            // Try secondary category if primary not found
            if ($storeCategory2Id && isset($storeCategories[$storeCategory2Id])) {
                error_log("[Category Extraction] Using secondary category ID $storeCategory2Id");
                $storeCategoryId = $storeCategory2Id;
            } else {
                error_log("[Category Extraction] Secondary category ID also not found. Available IDs: " . implode(', ', array_keys($storeCategories)));
                return $hierarchy;
            }
        }

        $category = $storeCategories[$storeCategoryId];
        $level = $category['level'] ?? 0;

        error_log("[Category Extraction] Processing category ID $storeCategoryId: '" . ($category['name'] ?? 'unnamed') . "' at level $level");

        foreach (\FAS\Utils\StoreCategoryHierarchy::path($storeCategories, $storeCategoryId) as $pathLevel=>$ancestor) {
            $hierarchy['cat' . $pathLevel . '_id'] = $ancestor['id'];
            $hierarchy['cat' . $pathLevel . '_name'] = $ancestor['name'];
        }

        return $hierarchy;
    }

    /**
     * Sync product from eBay data
     * @param array $ebayData Product data from eBay API
     * @param \FAS\Integrations\EbayAPI|null $ebayAPI Optional EbayAPI instance for store category extraction
     */
    public function syncFromEbay($ebayData, $ebayAPI = null)
    {
        if ($this->websitePricingReady()) {
            $sourcePrice=$ebayData['price']??null;
            \FAS\Utils\WebsitePrice::cents(is_float($sourcePrice)?(string)$sourcePrice:$sourcePrice,$ebayData['currency']??null);
        }
        $existing = $this->getByEbayId($ebayData['id']);

        // Priority 1: Use eBay's Brand and MPN fields if available (most reliable)
        $manufacturer = $ebayData['brand'] ?? null;
        $model = $ebayData['mpn'] ?? null;

        // Defensive: Ensure manufacturer and model are strings (handle arrays)
        // eBay can return arrays when there are multiple values for the same field
        if (is_array($manufacturer)) {
            $manufacturer = implode(', ', $manufacturer);
        }
        if (is_array($model)) {
            $model = implode(', ', $model);
        }

        // Priority 1.5: Always fetch Condition and SKU from GetItem API (most reliable)
        // GetSellerEvents does not reliably return these fields
        // Also get dimensions, weight, description, brand, MPN, and images from GetItem
        $weight = $ebayData['weight'] ?? null;
        $length = $ebayData['length'] ?? null;
        $width = $ebayData['width'] ?? null;
        $height = $ebayData['height'] ?? null;
        $description = $ebayData['description'] ?? '';
        $sku = '';  // Will be fetched from GetItem
        $condition = '';  // Will be fetched from GetItem

        $images = $ebayData['images'] ?? [];
        $image = $ebayData['image'] ?? null;

        // ALWAYS call GetItem to fetch Condition and SKU (required fields)
        // Also fetch other fields if missing from GetSellerEvents
        // IMPORTANT: GetItem also provides store_category_id and store_category2_id
        if ($ebayAPI && isset($ebayData['id'])) {
            $itemDetails = $ebayAPI->getItemDetails($ebayData['id']);
            if ($itemDetails) {
                // Get condition (REQUIRED - always from GetItem)
                $condition = $itemDetails['condition'] ?? 'Used';

                // Get SKU (REQUIRED - always from GetItem)
                $sku = $itemDetails['sku'] ?? '';

                // Get store category IDs from GetItem (more reliable than GetSellerEvents)
                // Override any values from GetSellerEvents with GetItem data
                if (isset($itemDetails['store_category_id'])) {
                    $ebayData['store_category_id'] = $itemDetails['store_category_id'];
                }
                if (isset($itemDetails['store_category2_id'])) {
                    $ebayData['store_category2_id'] = $itemDetails['store_category2_id'];
                }

                // Get brand and model
                if (!$manufacturer && $itemDetails['brand']) {
                    $manufacturer = $itemDetails['brand'];
                }
                if (!$model && $itemDetails['mpn']) {
                    $model = $itemDetails['mpn'];
                }
                // Get dimensions and weight from GetItem
                if (!$weight && $itemDetails['weight']) {
                    $weight = $itemDetails['weight'];
                }
                if (!$length && $itemDetails['length']) {
                    $length = $itemDetails['length'];
                }
                if (!$width && $itemDetails['width']) {
                    $width = $itemDetails['width'];
                }
                if (!$height && $itemDetails['height']) {
                    $height = $itemDetails['height'];
                }
                // Get description and images from GetItem
                if (empty($description) && !empty($itemDetails['description'])) {
                    $description = $itemDetails['description'];
                }
                if (empty($images) && !empty($itemDetails['images'])) {
                    $images = $itemDetails['images'];
                    $image = $itemDetails['image'];
                }
            }
        }

        // Defensive: Ensure sku is a string (handle arrays)
        if (is_array($sku)) {
            $sku = implode(', ', $sku);
        }

        // If SKU is empty or null (but not '0'), use ebay_item_id as fallback
        if ($sku === '' || $sku === null) {
            $sku = $ebayData['id'];
        }

        // Extract full 3-level eBay store category hierarchy
        // Uses eBay GetStore API to fetch custom store categories
        error_log("[Product Sync] Item {$ebayData['id']}: Extracting category hierarchy from store_category_id=" . ($ebayData['store_category_id'] ?? 'null') . ", store_category2_id=" . ($ebayData['store_category2_id'] ?? 'null'));

        $storeCategoryHierarchy = $this->extractStoreCategoryHierarchy(
            $ebayData['store_category_id'] ?? null,
            $ebayData['store_category2_id'] ?? null,
            $ebayAPI
        );

        error_log("[Product Sync] Item {$ebayData['id']}: Category hierarchy extracted - L1: " . ($storeCategoryHierarchy['cat1_name'] ?? 'none') . ", L2: " . ($storeCategoryHierarchy['cat2_name'] ?? 'none') . ", L3: " . ($storeCategoryHierarchy['cat3_name'] ?? 'none'));

        // Map eBay category to local category using store category level 1 first, then standard mapping
        $category = $this->mapEbayCategory(
            $ebayData['ebay_category_name'] ?? null,
            $ebayData['ebay_category_id'] ?? null,
            $ebayData['title'],
            $storeCategoryHierarchy['cat1_name'] ?? null
        );

        // Priority 2: Extract category, manufacturer and model from store categories (ONLY as fallback)
        $storeCategoryFound = false;
        if ($ebayAPI && isset($ebayData['store_category_id']) && $ebayData['store_category_id']) {
            $extracted = $ebayAPI->extractCategoryMfgModelFromStoreCategory($ebayData['store_category_id']);
            if ($extracted['category']) {
                $category = $extracted['category'];
                // Only use store category mfg/model if eBay fields are not available
                if (!$manufacturer) {
                    $manufacturer = $extracted['manufacturer'];
                }
                if (!$model) {
                    $model = $extracted['model'];
                }
                $storeCategoryFound = true;
            }
        }

        // Try secondary store category if primary didn't yield category
        if ($ebayAPI && !$storeCategoryFound && isset($ebayData['store_category2_id']) && $ebayData['store_category2_id']) {
            $extracted = $ebayAPI->extractCategoryMfgModelFromStoreCategory($ebayData['store_category2_id']);
            if ($extracted['category']) {
                $category = $extracted['category'];
                // Only use store category mfg/model if eBay fields are not available
                if (!$manufacturer) {
                    $manufacturer = $extracted['manufacturer'];
                }
                if (!$model) {
                    $model = $extracted['model'];
                }
            }
        }


        $productData = [
            'ebay_item_id' => $ebayData['id'],
            'sku' => $sku,
            'name' => $ebayData['title'],
            'description' => $description,
            'price' => $ebayData['price'],
            'currency' => $ebayData['currency'] ?? null,
            'quantity' => $ebayData['quantity'] ?? 1,
            'category' => $category,
            'manufacturer' => $manufacturer,
            'model' => $model,
            'condition_name' => $condition,  // Fetched from GetItem API
            'weight' => $weight,
            'length' => $length,
            'width' => $width,
            'height' => $height,
            'image_url' => $image,
            'images' => $images,
            'ebay_url' => $ebayData['url'] ?? null,
            'source' => 'ebay',
            // Store exact eBay store category hierarchy (all 3 levels)
            'ebay_store_cat1_id' => $storeCategoryHierarchy['cat1_id'],
            'ebay_store_cat1_name' => $storeCategoryHierarchy['cat1_name'],
            'ebay_store_cat2_id' => $storeCategoryHierarchy['cat2_id'],
            'ebay_store_cat2_name' => $storeCategoryHierarchy['cat2_name'],
            'ebay_store_cat3_id' => $storeCategoryHierarchy['cat3_id'],
            'ebay_store_cat3_name' => $storeCategoryHierarchy['cat3_name']
        ];

        // Check if product has required shipping dimensions/weight
        // If missing, set show_on_website to 0 (unlisted) until admin adds them
        $hasDimensions = !empty($weight) && !empty($length) && !empty($width) && !empty($height);

        if ($existing) {
            // Don't update category on sync - preserve admin's setting
            unset($productData['category']);

            // ALWAYS update eBay store category hierarchy - this must stay in sync with eBay
            // These fields represent the exact eBay store structure and should always reflect current state

            // Always update manufacturer if we have Brand from eBay (most reliable source)
            // Only preserve existing manufacturer if we don't have Brand from eBay
            if (empty($ebayData['brand']) && !empty($existing['manufacturer'])) {
                unset($productData['manufacturer']);
            }

            // Always update model if we have MPN from eBay (most reliable source)
            // Only preserve existing model if we don't have MPN from eBay
            if (empty($ebayData['mpn']) && !empty($existing['model'])) {
                unset($productData['model']);
            }

            // Preserve existing dimensions/weight if eBay doesn't provide them
            if (empty($weight) && !empty($existing['weight'])) {
                unset($productData['weight']);
            }
            if (empty($length) && !empty($existing['length'])) {
                unset($productData['length']);
            }
            if (empty($width) && !empty($existing['width'])) {
                unset($productData['width']);
            }
            if (empty($height) && !empty($existing['height'])) {
                unset($productData['height']);
            }

            // If this update removes dimensions/weight, hide from website
            if (!$hasDimensions) {
                $productData['show_on_website'] = 0;
                error_log("[Product Sync] Item {$ebayData['id']} missing dimensions/weight - hiding from website");
            }

            return $this->writeProductUpdate($existing['id'], $productData, true);
        } else {
            // New eBay products: only show on website if they have complete dimensions/weight
            if ($hasDimensions) {
                $productData['show_on_website'] = 1;
            } else {
                $productData['show_on_website'] = 0;
                error_log("[Product Sync] New item {$ebayData['id']} missing dimensions/weight - hiding from website");
            }
            if (!$this->websitePricingReady()) return $this->create($productData);
            $ownsTransaction = !$this->db->inTransaction();
            if ($ownsTransaction) $this->db->beginTransaction();
            try {
                $id = $this->create($productData);
                if (!$id) throw new \RuntimeException('Product creation failed.');
                \FAS\Utils\WebsitePrice::sync($this->db, (int)$id, $productData);
                if ($ownsTransaction) $this->db->commit();
                return $id;
            } catch (\Throwable $e) {
                if ($ownsTransaction && $this->db->inTransaction()) $this->db->rollBack();
                throw $e;
            }
        }
    }

    public function updateImages($prodId, $newImagesJson, $expectedImagesJson = null) {
        $sql = "UPDATE products SET images = :imgs WHERE id = :pid
            AND (images IS NULL OR images <> :changed)";
        if (func_num_args() >= 3) {
            $sql .= $expectedImagesJson === null ? ' AND images IS NULL' : ' AND images = :expected';
        }
        $stmt = $this->db->prepare($sql);
        $stmt->bindParam(':imgs', $newImagesJson);
        $stmt->bindParam(':pid', $prodId);
        $stmt->bindParam(':changed', $newImagesJson);
        if (func_num_args() >= 3 && $expectedImagesJson !== null) {
            $stmt->bindParam(':expected', $expectedImagesJson);
        }
        return $stmt->execute() && $stmt->rowCount() === 1;
    }

    public function removeAdditionalImage($prodId, $imagePath, string $applicationRoot, ?string $expectedSnapshot = null, ?string &$updatedSnapshot = null): bool
    {
        $updatedSnapshot = null;
        if (!filter_var($prodId, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]])
            || !is_string($imagePath) || $imagePath === '' || $this->db->inTransaction()) {
            return false;
        }

        $this->db->beginTransaction();
        try {
            $product = $this->getById($prodId, true);
            if ($expectedSnapshot !== null && (!$product || !hash_equals(
                \FAS\Utils\ProductSyncOwnership::snapshot($this->db, $product), $expectedSnapshot
            ))) {
                throw new \FAS\Utils\ProductSyncConflict('This product changed since you opened it. Reload before removing an image.');
            }
            $rawImages = $product['images'] ?? null;
            $images = is_string($rawImages) ? json_decode($rawImages, true) : null;
            if (!$product || !is_array($images) || array_values($images) !== $images
                || count(array_filter($images, 'is_string')) !== count($images)
                || !in_array($imagePath, $images, true)) {
                throw new \InvalidArgumentException('Image is not a stored additional image');
            }

            $file = $this->localAdditionalImageFile($imagePath, $applicationRoot);
            $fileStat = $file === null ? null : lstat($file);
            $remaining = array_values(array_filter($images, static function ($image) use ($imagePath) {
                return $image !== $imagePath;
            }));
            if (!$this->updateImages($prodId, json_encode($remaining, JSON_THROW_ON_ERROR), $rawImages)) {
                throw new \InvalidArgumentException('Image list changed');
            }
            $deleteFile = $file !== null && !$this->hasAdditionalImageReference($imagePath);
            // Read under the same transaction so a concurrent edit cannot be absorbed into the token.
            $nextSnapshot = $expectedSnapshot === null ? null : \FAS\Utils\ProductSyncOwnership::snapshot(
                $this->db, $this->getById($prodId, true)
            );
            if (!$this->db->commit()) throw new \RuntimeException('Image removal commit unconfirmed.');
            $updatedSnapshot = $nextSnapshot;
        } catch (\InvalidArgumentException $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            return false;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }

        // Cleanup follows a durable DB change. Failed cleanup retains the file;
        // it never deletes an image following a failed/no-op inventory update.
        // The site's SQLite writer lock prevents a concurrent product save
        // from adding a reference between the last reference scan and unlink.
        // Other drivers retain the upload until serialized cleanup is available.
        if ($deleteFile && $this->db->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $cleanupTransaction = false;
            try {
                $this->db->exec('BEGIN IMMEDIATE');
                $cleanupTransaction = true;
                clearstatcache(true);
                $currentFile = $this->localAdditionalImageFile($imagePath, $applicationRoot);
                $currentStat = $currentFile === null ? false : lstat($currentFile);
                if ($currentFile === $file && $currentStat && $fileStat
                    && $currentStat['dev'] === $fileStat['dev'] && $currentStat['ino'] === $fileStat['ino']
                    && !$this->hasAdditionalImageReference($imagePath)) {
                    @unlink($file);
                }
                $this->db->exec('COMMIT');
                $cleanupTransaction = false;
            } catch (\Throwable $e) {
                if ($cleanupTransaction) {
                    try { $this->db->exec('ROLLBACK'); } catch (\Throwable $ignored) {}
                }
                // A changed path or unreadable reference leaves cleanup pending.
            }
        }
        return true;
    }

    private function localAdditionalImageFile(string $imagePath, string $applicationRoot): ?string
    {
        if (preg_match('~^https?://~', $imagePath)) return null;
        if (strpos($imagePath, "\0") !== false || strpos($imagePath, '\\') !== false) {
            throw new \InvalidArgumentException('Invalid local image path');
        }
        $relative = $imagePath[0] === '/' ? substr($imagePath, 1) : $imagePath;
        foreach (explode('/', $relative) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                throw new \InvalidArgumentException('Invalid local image path');
            }
        }
        if ($relative === 'gallery/uploads') throw new \InvalidArgumentException('Image path is a directory');
        if (strpos($relative, 'gallery/uploads/') !== 0) return null;

        $root = realpath($applicationRoot);
        if ($root === false) throw new \InvalidArgumentException('Upload root unavailable');
        $uploads = $root . '/gallery/uploads';
        $path = $root;
        foreach (explode('/', $relative) as $part) {
            $path .= '/' . $part;
            if (is_link($path)) throw new \InvalidArgumentException('Symlink image path');
        }
        $canonical = realpath($path);
        $stat = $canonical === false ? false : lstat($path);
        if ($canonical === false || $canonical !== $path || strpos($canonical, $uploads . '/') !== 0
            || !$stat || ($stat['mode'] & 0170000) !== 0100000) {
            throw new \InvalidArgumentException('Image is not a contained regular upload');
        }
        return $canonical;
    }

    private function hasAdditionalImageReference(string $imagePath): bool
    {
        $relative = $this->additionalImageReferencePath($imagePath);
        $stmt = $this->db->query('SELECT image_url, images FROM products');
        while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
            $primary = (string) ($row['image_url'] ?? '');
            if ($primary !== '') {
                $primaryPath = $this->additionalImageReferencePath($primary);
                if ($primaryPath === null || $primaryPath === $relative) return true;
            }
            if (empty($row['images'])) continue;
            $images = json_decode($row['images'], true);
            // Unreadable lists cannot establish that the upload is unreferenced.
            if (!is_array($images)) return true;
            foreach ($images as $image) {
                if (!is_string($image)) return true;
                $referencePath = $this->additionalImageReferencePath($image);
                if ($referencePath === null || $referencePath === $relative) return true;
            }
        }
        return false;
    }

    private function additionalImageReferencePath(string $image): ?string
    {
        $path = parse_url(str_replace('\\', '/', trim($image)), PHP_URL_PATH);
        if (!is_string($path)) return null;
        $path = rawurldecode($path);
        if (strpos($path, "\0") !== false) return null;
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') continue;
            if ($part === '..') { array_pop($parts); continue; }
            $parts[] = $part;
        }
        // Host aliases are treated conservatively: a matching URL path keeps
        // the upload even if its hostname cannot be established as local.
        return implode('/', $parts);
    }

    /**
     * Get all products that are currently visible on the storefront.
     *
     * This is used by feed/export style integrations that should mirror the
     * public catalog rather than the admin inventory view.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getAllVisibleForFeed()
    {
        $sql = "SELECT * FROM products
                WHERE is_active = 1 AND show_on_website = 1
                ORDER BY created_at DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute();

        require_once __DIR__ . '/../utils/ProductContent.php';
        return \FAS\Utils\ProductContent::applyPublished($this->db, $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Get full eBay store category path for a product
     * Returns formatted string like "Motorcycle > Honda > CR500"
     *
     * @param array $product Product data array
     * @return string|null Category path or null if no eBay categories
     */
    public function getEbayStoreCategoryPath($product)
    {
        $path = [];

        if (!empty($product['ebay_store_cat1_name'])) {
            $path[] = $product['ebay_store_cat1_name'];
        }
        if (!empty($product['ebay_store_cat2_name'])) {
            $path[] = $product['ebay_store_cat2_name'];
        }
        if (!empty($product['ebay_store_cat3_name'])) {
            $path[] = $product['ebay_store_cat3_name'];
        }

        return !empty($path) ? implode(' > ', $path) : null;
    }

    /**
     * Get eBay store categories as an array
     * Returns array with level => name mapping
     *
     * @param array $product Product data array
     * @return array Array of categories [1 => 'Level 1', 2 => 'Level 2', 3 => 'Level 3']
     */
    public function getEbayStoreCategoryArray($product)
    {
        $categories = [];

        if (!empty($product['ebay_store_cat1_name'])) {
            $categories[1] = $product['ebay_store_cat1_name'];
        }
        if (!empty($product['ebay_store_cat2_name'])) {
            $categories[2] = $product['ebay_store_cat2_name'];
        }
        if (!empty($product['ebay_store_cat3_name'])) {
            $categories[3] = $product['ebay_store_cat3_name'];
        }

        return $categories;
    }

    /** Category IDs may be a scalar legacy ID or a derived group of equivalent siblings. */
    private function ebayCategoryPredicate($cat1Id, $cat2Id, $cat3Id, array &$params): string
    {
        foreach (['ebay_store_cat3_id'=>$cat3Id, 'ebay_store_cat2_id'=>$cat2Id, 'ebay_store_cat1_id'=>$cat1Id] as $column=>$value) {
            if (!$value) continue;
            $ids = array_values(array_unique((array)$value));
            $params = array_merge($params, $ids);
            return " AND {$column} IN (" . implode(',', array_fill(0, count($ids), '?')) . ")";
        }
        return '';
    }

    /** Active mappings override stale imported categories; unmapped inventory keeps its stored category. */
    private function homepageCategoryPredicate($category, array &$params): string
    {
        if ($category === null || $category === '') {
            return '';
        }
        $params[] = $category;
        $params[] = $category;
        return " AND (
            EXISTS (SELECT 1 FROM homepage_category_mappings h
                WHERE h.is_active = 1 AND LOWER(TRIM(h.homepage_category)) = LOWER(TRIM(?))
                  AND UPPER(TRIM(h.ebay_store_cat1_name)) = UPPER(TRIM(products.ebay_store_cat1_name)))
            OR (LOWER(TRIM(products.category)) = LOWER(TRIM(?)) AND NOT EXISTS (
                SELECT 1 FROM homepage_category_mappings h WHERE h.is_active = 1
                  AND UPPER(TRIM(h.ebay_store_cat1_name)) = UPPER(TRIM(products.ebay_store_cat1_name))))
        )";
    }

    public function getAllByEbayCategory($page = 1, $perPage = 24, $cat1Id = null, $cat2Id = null, $cat3Id = null, $search = null, $manufacturer = null, $includeHidden = false, $model = null, $homepageCategory = null)
    {
        $manufacturerSql = \FAS\Utils\ReviewedProductFacts::identifierSql('manufacturer');
        $modelSql = \FAS\Utils\ReviewedProductFacts::identifierSql('model');
        if ($search !== null && trim((string)$search) !== '') {
            return $this->searchByEbayCategory($page, $perPage, $cat1Id, $cat2Id, $cat3Id, $search, $manufacturer, $includeHidden, $model, $homepageCategory);
        }

        $offset = ($page - 1) * $perPage;

        $sql = "SELECT * FROM products WHERE is_active = 1";
        if (!$includeHidden) {
            $sql .= " AND show_on_website = 1";
        }
        $params = [];

        $sql .= $this->ebayCategoryPredicate($cat1Id, $cat2Id, $cat3Id, $params);

        if ($manufacturer) {
            $sql .= " AND LOWER(TRIM({$manufacturerSql})) = LOWER(TRIM(?))";
            $params[] = $manufacturer;
        }

        if ($model) {
            $sql .= " AND LOWER(TRIM({$modelSql})) = LOWER(TRIM(?))";
            $params[] = $model;
        }

        if ($search) {
            $sql .= " AND (name LIKE ? OR description LIKE ? OR sku LIKE ?)";
            $searchTerm = "%{$search}%";
            $params[] = $searchTerm;
            $params[] = $searchTerm;
            $params[] = $searchTerm;
        }

        $sql .= $this->homepageCategoryPredicate($homepageCategory, $params);
        $sql .= " ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?";
        $params[] = $perPage;
        $params[] = $offset;

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Get count of products filtered by eBay store category IDs
     */
    public function getCountByEbayCategory($cat1Id = null, $cat2Id = null, $cat3Id = null, $search = null, $manufacturer = null, $includeHidden = false, $model = null, $homepageCategory = null)
    {
        $manufacturerSql = \FAS\Utils\ReviewedProductFacts::identifierSql('manufacturer');
        $modelSql = \FAS\Utils\ReviewedProductFacts::identifierSql('model');
        if ($search !== null && trim((string)$search) !== '') {
            return count($this->searchByEbayCategory(1, 0, $cat1Id, $cat2Id, $cat3Id, $search, $manufacturer, $includeHidden, $model, $homepageCategory));
        }

        $sql = "SELECT COUNT(*) as total FROM products WHERE is_active = 1";
        if (!$includeHidden) {
            $sql .= " AND show_on_website = 1";
        }
        $params = [];

        $sql .= $this->ebayCategoryPredicate($cat1Id, $cat2Id, $cat3Id, $params);

        if ($manufacturer) {
            $sql .= " AND LOWER(TRIM({$manufacturerSql})) = LOWER(TRIM(?))";
            $params[] = $manufacturer;
        }

        if ($model) {
            $sql .= " AND LOWER(TRIM({$modelSql})) = LOWER(TRIM(?))";
            $params[] = $model;
        }

        if ($search) {
            $sql .= " AND (name LIKE ? OR description LIKE ? OR sku LIKE ?)";
            $searchTerm = "%{$search}%";
            $params[] = $searchTerm;
            $params[] = $searchTerm;
            $params[] = $searchTerm;
        }

        $sql .= $this->homepageCategoryPredicate($homepageCategory, $params);
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        $result = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $result['total'];
    }

    /**
     * Get eBay store category IDs that currently have visible products.
     *
     * Returns a lookup array keyed by category ID so sidebar hierarchies can be
     * pruned without exposing empty branches to customers.
     */
    public function getSearchSuggestionQueries($search, int $limit = 6): array
    {
        $tokens = $this->tokenizeProductSearch($search);
        if (empty($tokens)) {
            return [];
        }

        $suggestions = [];
        foreach ($tokens as $index => $token) {
            $variants = $this->expandProductSearchToken($token);
            foreach ($variants as $variant) {
                if ($variant === $token || strlen($variant) < 2) {
                    continue;
                }

                $suggestionTokens = $tokens;
                $suggestionTokens[$index] = $variant;
                $suggestion = trim(implode(' ', $suggestionTokens));
                if ($suggestion !== '' && $suggestion !== implode(' ', $tokens)) {
                    $suggestions[$suggestion] = $suggestion;
                }

                if (count($suggestions) >= $limit) {
                    break 2;
                }
            }
        }

        return array_values($suggestions);
    }

    public function getSearchFallbackRecommendations($search, int $limit = 6, array $excludeIds = [], $cat1Id = null, $cat2Id = null, $cat3Id = null, $manufacturer = null, $includeHidden = false, $model = null): array
    {
        $excludeIds = array_values(array_unique(array_filter(array_map('intval', $excludeIds), function ($id) {
            return $id > 0;
        })));
        $candidates = $this->getSearchCandidateProductsByEbayCategory($cat1Id, $cat2Id, $cat3Id, $manufacturer, $includeHidden, $model);
        $ranked = [];

        foreach ($candidates as $product) {
            if (in_array((int)($product['id'] ?? 0), $excludeIds, true)) {
                continue;
            }

            $score = $this->productSearchScore($product, (string)$search, true);
            if ($score > 0) {
                $ranked[] = [
                    'score' => $score,
                    'product' => $product,
                ];
            }
        }

        usort($ranked, function ($a, $b) {
            if ($a['score'] !== $b['score']) {
                return $b['score'] <=> $a['score'];
            }

            return strtotime((string)($b['product']['created_at'] ?? '')) <=> strtotime((string)($a['product']['created_at'] ?? ''));
        });

        return array_column(array_slice($ranked, 0, $limit), 'product');
    }

    private function searchByEbayCategory($page, $perPage, $cat1Id, $cat2Id, $cat3Id, $search, $manufacturer, $includeHidden, $model, $homepageCategory = null): array
    {
        $page = max(1, (int)$page);
        $perPage = (int)$perPage;
        $candidates = $this->getSearchCandidateProductsByEbayCategory($cat1Id, $cat2Id, $cat3Id, $manufacturer, $includeHidden, $model, $homepageCategory);
        $ranked = [];

        foreach ($candidates as $product) {
            $exactIdentifier = $this->matchesExactSearchIdentifier($product, (string)$search);
            $score = $this->productSearchScore($product, (string)$search, false);
            if ($score > 0 || $exactIdentifier) {
                $ranked[] = [
                    'exact_identifier' => $exactIdentifier,
                    'score' => $score,
                    'product' => $product,
                ];
            }
        }

        usort($ranked, function ($a, $b) {
            if ($a['exact_identifier'] !== $b['exact_identifier']) {
                return $b['exact_identifier'] <=> $a['exact_identifier'];
            }
            if ($a['score'] !== $b['score']) {
                return $b['score'] <=> $a['score'];
            }

            return strtotime((string)($b['product']['created_at'] ?? '')) <=> strtotime((string)($a['product']['created_at'] ?? ''));
        });

        $products = array_column($ranked, 'product');
        if ($perPage <= 0) {
            return $products;
        }

        return array_slice($products, ($page - 1) * $perPage, $perPage);
    }

    /**
     * Part-number keyword matching accepts only hyphen/space variants of a
     * complete source identifier. Model browsing and fitment remain separate.
     */
    private function normalizeExactSearchIdentifier(string $value): ?string
    {
        $value = trim($value);
        if (!preg_match('/^[a-z0-9]+(?:[ -]+[a-z0-9]+)*$/iD', $value)) {
            return null;
        }
        $compact = strtolower(str_replace(['-', ' '], '', $value));
        return strlen($compact) >= 2 ? $compact : null;
    }

    private function matchesExactSearchIdentifier(array $product, string $search): bool
    {
        $needle = $this->normalizeExactSearchIdentifier($search);
        if ($needle === null) {
            return false;
        }
        $reviewed = \FAS\Utils\ReviewedProductFacts::identifiers($product);
        foreach ([$product['sku'] ?? '', $reviewed['mpn'] ?? $product['model'] ?? ''] as $identifier) {
            if ($this->normalizeExactSearchIdentifier((string)$identifier) === $needle) {
                return true;
            }
        }
        return false;
    }

    private function getSearchCandidateProductsByEbayCategory($cat1Id = null, $cat2Id = null, $cat3Id = null, $manufacturer = null, $includeHidden = false, $model = null, $homepageCategory = null): array
    {
        $manufacturerSql = \FAS\Utils\ReviewedProductFacts::identifierSql('manufacturer');
        $modelSql = \FAS\Utils\ReviewedProductFacts::identifierSql('model');
        $sql = "SELECT * FROM products WHERE is_active = 1";
        $params = [];

        if (!$includeHidden) {
            $sql .= " AND show_on_website = 1";
        }

        $sql .= $this->ebayCategoryPredicate($cat1Id, $cat2Id, $cat3Id, $params);

        if ($manufacturer) {
            $sql .= " AND LOWER(TRIM({$manufacturerSql})) = LOWER(TRIM(?))";
            $params[] = $manufacturer;
        }

        if ($model) {
            $sql .= " AND LOWER(TRIM({$modelSql})) = LOWER(TRIM(?))";
            $params[] = $model;
        }

        $sql .= $this->homepageCategoryPredicate($homepageCategory, $params);
        $sql .= " ORDER BY created_at DESC, id DESC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function productSearchScore(array $product, string $search, bool $relaxed = false): int
    {
        $groups = $this->buildProductSearchTokenGroups($search);
        if (empty($groups)) {
            return 0;
        }

        $fields = $this->buildProductSearchFieldText($product);
        $productTokens = $this->productSearchCorpusTokens($fields);
        $phrase = $this->normalizeProductSearchText($search);
        $score = 0;

        if ($phrase !== '') {
            if (strpos($fields['name'], $phrase) !== false) {
                $score += 90;
            }
            if (strpos($fields['sku'], str_replace(' ', '', $phrase)) !== false) {
                $score += 80;
            }
            if (strpos($fields['category'], $phrase) !== false) {
                $score += 45;
            }
            if (strpos($fields['description'], $phrase) !== false) {
                $score += 20;
            }
        }

        $matchedGroups = 0;
        foreach ($groups as $group) {
            $groupScore = 0;

            foreach ($group as $variant) {
                $variant = $this->normalizeProductSearchText($variant);
                if ($variant === '') {
                    continue;
                }

                $variantNoSpace = str_replace(' ', '', $variant);
                if (strpos($fields['sku'], $variantNoSpace) !== false) {
                    $groupScore = max($groupScore, 70);
                }
                if (strpos($fields['name'], $variant) !== false) {
                    $groupScore = max($groupScore, 55);
                }
                if (strpos($fields['manufacturer_model'], $variant) !== false) {
                    $groupScore = max($groupScore, 45);
                }
                if (strpos($fields['category'], $variant) !== false) {
                    $groupScore = max($groupScore, 35);
                }
                if (strpos($fields['description'], $variant) !== false) {
                    $groupScore = max($groupScore, 16);
                }
            }

            if ($groupScore === 0) {
                $token = $group[0] ?? '';
                foreach ($productTokens as $candidateToken) {
                    if ($this->isLikelyTypoMatch($token, $candidateToken)) {
                        $groupScore = 18;
                        break;
                    }
                }
            }

            if ($groupScore > 0) {
                $matchedGroups++;
                $score += $groupScore;
            }
        }

        $minimumMatches = $relaxed ? 1 : (count($groups) <= 2 ? count($groups) : max(2, (int)ceil(count($groups) * 0.7)));
        if ($matchedGroups < $minimumMatches) {
            return 0;
        }

        return $score + ($matchedGroups * 10);
    }

    private function buildProductSearchFieldText(array $product): array
    {
        $category = implode(' ', array_filter([
            $product['category'] ?? '',
            $product['ebay_store_cat1_name'] ?? '',
            $product['ebay_store_cat2_name'] ?? '',
            $product['ebay_store_cat3_name'] ?? '',
        ]));
        $reviewed = \FAS\Utils\ReviewedProductFacts::identifiers($product);
        $manufacturerModel = trim((string)($reviewed['brand'] ?? $product['manufacturer'] ?? '') . ' ' . (string)($reviewed['mpn'] ?? $product['model'] ?? ''));

        return [
            'name' => $this->normalizeProductSearchText($product['name'] ?? ''),
            'sku' => str_replace(' ', '', $this->normalizeProductSearchText($product['sku'] ?? '')),
            'description' => $this->normalizeProductSearchText(strip_tags((string)($product['description'] ?? ''))),
            'manufacturer_model' => $this->normalizeProductSearchText($manufacturerModel),
            'category' => $this->normalizeProductSearchText($category),
        ];
    }

    private function buildProductSearchTokenGroups(string $search): array
    {
        $tokens = $this->tokenizeProductSearch($search);
        $groups = [];

        foreach ($tokens as $token) {
            $variants = $this->expandProductSearchToken($token);
            if (!empty($variants)) {
                $groups[] = $variants;
            }
        }

        return $groups;
    }

    private function tokenizeProductSearch($search): array
    {
        $normalized = $this->normalizeProductSearchText($search);
        if ($normalized === '') {
            return [];
        }

        $tokens = preg_split('/\s+/', $normalized, -1, PREG_SPLIT_NO_EMPTY);
        return array_values(array_filter($tokens ?: [], function ($token) {
            return strlen($token) >= 2;
        }));
    }

    private function expandProductSearchToken(string $token): array
    {
    $token = $this->normalizeProductSearchText($token);
        if ($token === '') {
            return [];
        }

        $variants = [$token];
        if (isset(self::SEARCH_CORRECTIONS[$token])) {
            $variants[] = self::SEARCH_CORRECTIONS[$token];
        }

        $synonyms = $this->bidirectionalSearchSynonyms();
        $baseVariants = $variants;
        foreach ($baseVariants as $variant) {
            foreach ($synonyms[$variant] ?? [] as $synonym) {
                $variants[] = $synonym;
            }
        }

    return array_values(array_unique(array_filter(array_map(function ($variant) {
    return $this->normalizeProductSearchText($variant);
    }, $variants))));
    }

    private function buildSqlSearchTerms($search, int $limit = 12): array
    {
    $rawSearch = trim((string)$search);
    $normalizedSearch = $this->normalizeProductSearchText($rawSearch);
    $terms = [];

    if ($rawSearch !== '') {
    $terms[] = $rawSearch;
    }
    if ($normalizedSearch !== '' && $normalizedSearch !== $rawSearch) {
    $terms[] = $normalizedSearch;
    }

    foreach ($this->tokenizeProductSearch($search) as $token) {
    foreach ($this->expandProductSearchToken($token) as $variant) {
    if (strlen($variant) >= 2) {
    $terms[] = $variant;
    }
    }
    if (count($terms) >= $limit) {
    break;
    }
    }

    $terms = array_values(array_unique(array_filter(array_map('trim', $terms))));
    return array_slice($terms, 0, max(1, $limit));
    }

    private function productSearchCorpusTokens(array $fields): array
    {
        $combined = implode(' ', [
            $fields['name'] ?? '',
            $fields['sku'] ?? '',
            $fields['manufacturer_model'] ?? '',
            $fields['category'] ?? '',
        ]);
        $tokens = preg_split('/\s+/', $combined, -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_unique(array_filter($tokens ?: [], function ($token) {
            return strlen($token) >= 3;
        })));
    }

    private function normalizeProductSearchText($value): string
    {
        $text = strtolower(html_entity_decode(strip_tags((string)$value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $text = str_replace(['&', '+'], ' and ', $text);
        $text = preg_replace('/[^a-z0-9]+/', ' ', $text);
        return trim((string)preg_replace('/\s+/', ' ', $text));
    }

    private function isLikelyTypoMatch(string $needle, string $candidate): bool
    {
        $needle = $this->normalizeProductSearchText($needle);
        $candidate = $this->normalizeProductSearchText($candidate);
        $needleLength = strlen($needle);
        $candidateLength = strlen($candidate);

        if ($needleLength < 4 || $candidateLength < 4 || abs($needleLength - $candidateLength) > 2) {
            return false;
        }

        if ($needle[0] !== $candidate[0]) {
            return false;
        }

        $distance = levenshtein($needle, $candidate);
        $threshold = $needleLength <= 5 ? 1 : 2;

        return $distance <= $threshold;
    }

    private function bidirectionalSearchSynonyms(): array
    {
        static $map = null;
        if ($map !== null) {
            return $map;
        }

        $map = [];
        foreach (self::SEARCH_SYNONYMS as $canonical => $synonyms) {
            $canonical = $this->normalizeProductSearchText($canonical);
            $allTerms = array_values(array_unique(array_merge([$canonical], array_map(function ($synonym) {
                return $this->normalizeProductSearchText($synonym);
            }, $synonyms))));

            foreach ($allTerms as $term) {
                if ($term === '') {
                    continue;
                }
                $map[$term] = array_values(array_unique(array_merge($map[$term] ?? [], $allTerms)));
            }
        }

        return $map;
    }

    public function getVisibleEbayCategoryIds($includeHidden = false)
    {
        $sql = "SELECT ebay_store_cat1_id, ebay_store_cat2_id, ebay_store_cat3_id
                FROM products
                WHERE is_active = 1";
        if (!$includeHidden) {
            $sql .= " AND show_on_website = 1";
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute();

        $visibleCategoryIds = [];

        while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
            foreach (['ebay_store_cat1_id', 'ebay_store_cat2_id', 'ebay_store_cat3_id'] as $field) {
                if (!empty($row[$field])) {
                    $visibleCategoryIds[(string)$row[$field]] = true;
                }
            }
        }

        return $visibleCategoryIds;
    }

    public function getVisibleByIds(array $ids, int $limit = 12): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function ($id) {
            return $id > 0;
        })));

        if (empty($ids)) {
            return [];
        }

        $ids = array_slice($ids, 0, max(1, $limit));
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $sql = "SELECT *
                FROM products
                WHERE is_active = 1
                  AND show_on_website = 1
                  AND id IN ({$placeholders})";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($ids);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $byId = [];
        foreach ($rows as $row) {
            $byId[(int)$row['id']] = $row;
        }

        $ordered = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
            }
        }

        return $ordered;
    }

    public function getBestSellingVisible(int $limit = 8, int $days = 90, array $excludeIds = []): array
    {
        $excludeIds = array_values(array_unique(array_filter(array_map('intval', $excludeIds), function ($id) {
            return $id > 0;
        })));
        $since = date('Y-m-d H:i:s', strtotime('-' . max(1, $days) . ' days'));

        $sql = "SELECT p.*, sales.units_sold, sales.last_order_at
                FROM products p
                INNER JOIN (
                    SELECT oi.product_id, SUM(oi.quantity) AS units_sold, MAX(o.created_at) AS last_order_at
                    FROM order_items oi
                    INNER JOIN orders o ON o.id = oi.order_id
                    WHERE o.created_at >= ?
                      AND (
                          o.payment_status IN ('completed', 'paid', 'approved')
                          OR o.order_status IN ('paid', 'processing', 'completed', 'shipped')
                      )
                    GROUP BY oi.product_id
                ) sales ON sales.product_id = p.id
                WHERE p.is_active = 1
                  AND p.show_on_website = 1";
        $params = [$since];

        if (!empty($excludeIds)) {
            $sql .= " AND p.id NOT IN (" . implode(',', array_fill(0, count($excludeIds), '?')) . ")";
            $params = array_merge($params, $excludeIds);
        }

        $sql .= " ORDER BY sales.units_sold DESC, sales.last_order_at DESC LIMIT ?";
        $params[] = max(1, $limit);

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function getRecentVisible(int $limit = 8, array $excludeIds = [], ?string $category = null, ?string $manufacturer = null, ?string $model = null): array
    {
        $manufacturerSql = \FAS\Utils\ReviewedProductFacts::identifierSql('manufacturer');
        $modelSql = \FAS\Utils\ReviewedProductFacts::identifierSql('model');
        $excludeIds = array_values(array_unique(array_filter(array_map('intval', $excludeIds), function ($id) {
            return $id > 0;
        })));

        $sql = "SELECT *
                FROM products
                WHERE is_active = 1
                  AND show_on_website = 1";
        $params = [];

        if (!empty($excludeIds)) {
            $sql .= " AND id NOT IN (" . implode(',', array_fill(0, count($excludeIds), '?')) . ")";
            $params = array_merge($params, $excludeIds);
        }

        if ($category !== null && trim($category) !== '') {
            $sql .= " AND (
                LOWER(TRIM(category)) = LOWER(TRIM(?))
                OR LOWER(TRIM(ebay_store_cat1_name)) = LOWER(TRIM(?))
                OR LOWER(TRIM(ebay_store_cat2_name)) = LOWER(TRIM(?))
                OR LOWER(TRIM(ebay_store_cat3_name)) = LOWER(TRIM(?))
            )";
            $params[] = $category;
            $params[] = $category;
            $params[] = $category;
            $params[] = $category;
        }

        if ($manufacturer !== null && trim($manufacturer) !== '') {
            $sql .= " AND LOWER(TRIM({$manufacturerSql})) = LOWER(TRIM(?))";
            $params[] = $manufacturer;
        }

        if ($model !== null && trim($model) !== '') {
            $sql .= " AND LOWER(TRIM({$modelSql})) = LOWER(TRIM(?))";
            $params[] = $model;
        }

        $sql .= " ORDER BY created_at DESC LIMIT ?";
        $params[] = max(1, $limit);

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function getRelatedVisible(array $product, int $limit = 4, array $excludeIds = []): array
    {
        $currentId = (int)($product['id'] ?? 0);
        if ($currentId > 0) {
            $excludeIds[] = $currentId;
        }

        $category = $product['ebay_store_cat3_name']
            ?? $product['ebay_store_cat2_name']
            ?? $product['ebay_store_cat1_name']
            ?? $product['category']
            ?? null;
        $reviewed = \FAS\Utils\ReviewedProductFacts::identifiers($product);
        $manufacturer = $reviewed['brand'] ?? $product['manufacturer'] ?? null;
        $model = $reviewed['mpn'] ?? $product['model'] ?? null;

        $related = [];
        if ($manufacturer !== null && trim((string)$manufacturer) !== '' && $model !== null && trim((string)$model) !== '') {
            $related = $this->getRecentVisible($limit, $excludeIds, null, (string)$manufacturer, (string)$model);
        }

        if (count($related) < $limit && $category !== null && trim((string)$category) !== '') {
            $more = $this->getRecentVisible($limit - count($related), array_merge($excludeIds, array_column($related, 'id')), (string)$category, null);
            $related = array_merge($related, $more);
        }

        if (count($related) < $limit && $manufacturer !== null && trim((string)$manufacturer) !== '') {
            $more = $this->getRecentVisible($limit - count($related), array_merge($excludeIds, array_column($related, 'id')), null, (string)$manufacturer);
            $related = array_merge($related, $more);
        }

        if (count($related) < $limit) {
            $more = $this->getRecentVisible($limit - count($related), array_merge($excludeIds, array_column($related, 'id')));
            $related = array_merge($related, $more);
        }

    return array_slice($related, 0, $limit);
    }

    public function getFreeShippingVisible(int $limit = 24, array $excludeIds = []): array
    {
    $excludeIds = array_values(array_unique(array_filter(array_map('intval', $excludeIds), function ($id) {
    return $id > 0;
    })));

    $sql = "SELECT *
    FROM products
    WHERE is_active = 1
    AND show_on_website = 1
    AND free_shipping = 1";
    $params = [];

    if (!empty($excludeIds)) {
    $sql .= " AND id NOT IN (" . implode(',', array_fill(0, count($excludeIds), '?')) . ")";
    $params = array_merge($params, $excludeIds);
    }

    $sql .= " ORDER BY created_at DESC LIMIT ?";
    $params[] = max(1, $limit);

    $stmt = $this->db->prepare($sql);
    $stmt->execute($params);

    return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function getOnSaleVisible(int $limit = 24, array $excludeIds = []): array
    {
    $excludeIds = array_values(array_unique(array_filter(array_map('intval', $excludeIds), function ($id) {
    return $id > 0;
    })));

    $sql = "SELECT *
    FROM products
    WHERE is_active = 1
    AND show_on_website = 1
    AND sale_price IS NOT NULL
    AND sale_price != ''
    AND (sale_price + 0) > 0
    AND (sale_price + 0) < (price + 0)";
    if ($this->hasWebsiteOverrideColumn()) $sql .= ' AND website_override_cents IS NULL';
    $params = [];

    if (!empty($excludeIds)) {
    $sql .= " AND id NOT IN (" . implode(',', array_fill(0, count($excludeIds), '?')) . ")";
    $params = array_merge($params, $excludeIds);
    }

    $sql .= " ORDER BY updated_at DESC, created_at DESC LIMIT ?";
    $params[] = max(1, $limit);

    $stmt = $this->db->prepare($sql);
    $stmt->execute($params);

    return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function getVisibleFitmentLandingPages(int $limit = 40, int $minProductCount = 2): array
    {
        $manufacturerSql = \FAS\Utils\ReviewedProductFacts::identifierSql('manufacturer');
        $modelSql = \FAS\Utils\ReviewedProductFacts::identifierSql('model');
    $sql = "SELECT
    {$manufacturerSql} AS manufacturer,
    {$modelSql} AS model,
    category,
    ebay_store_cat1_name,
    ebay_store_cat2_name,
    ebay_store_cat3_name,
    COUNT(*) AS product_count,
    MAX(updated_at) AS last_updated_at
    FROM products
    WHERE is_active = 1
    AND show_on_website = 1
    AND {$manufacturerSql} IS NOT NULL
    AND TRIM({$manufacturerSql}) != ''
    GROUP BY {$manufacturerSql}, {$modelSql}, category, ebay_store_cat1_name, ebay_store_cat2_name, ebay_store_cat3_name
    HAVING COUNT(*) >= ?
    ORDER BY product_count DESC, last_updated_at DESC
    LIMIT ?";

    $stmt = $this->db->prepare($sql);
    $stmt->execute([max(1, $minProductCount), max(1, $limit)]);

    return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
}
