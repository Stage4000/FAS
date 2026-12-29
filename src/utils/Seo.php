<?php
/**
 * Shared SEO helpers for canonical URLs, metadata, slugs, and schema payloads.
 */

namespace FAS\Utils;

require_once __DIR__ . '/ShippingRules.php';
require_once __DIR__ . '/ProductCondition.php';
require_once __DIR__ . '/ProductIdentifierOutput.php';
require_once __DIR__ . '/ProductContent.php';

class Seo
{
    private const BASE_URL = 'https://flipandstrip.com';
    private const RETURN_POLICY_DAYS = 30;


    /**
     * Eight item-specific, independently identified unrelated leading lines.
     * Two exact lines also contain an unrelated marketplace solicitation.
     * Exact source hashes bind the review to the current raw listing, not just a SKU.
     * A sync that changes any relevant source fact fails closed (the raw heading
     * remains visible for another review). No inventory or editorial record is written.
     */
    private const REVIEWED_IMPORTED_HEADINGS = [
        5684 => ['sku'=>'285921563804','source_hash'=>'b219b73348fb04ec6b7fa157eb89c1525d1e9c200d3ec7118d6967ddf89cada3','prefix_bytes'=>82,'prefix_sha'=>'8a8948ae96aabc3ab2cf0340c84188948138e325dc802722113e22a2c0ddb113','heading'=>'HARLEY DAVIDSON XL 883 1200 SPORTSTER 04-06 CLUTCH DERBY CHROME COVER # 34742-04'],
        5721 => ['sku'=>'285921534875','source_hash'=>'3cad5f0ec4a1dcb6d619fbb80f54d84eeb6b415ed31c62ced431257e301a15e1','prefix_bytes'=>129,'prefix_sha'=>'84f4a581b43be84bbf3af746ecb0e1170a3c5ad40788eb48e422432915a22f72','heading'=>'HARLEY DAVIDSON XL 883 1200 SPORTSTER 04-06 CLUTCH DERBY CHROME COVER # 34742-04 Please visit our eBay Store for more parts !!!!'],
        5730 => ['sku'=>'286556571481','source_hash'=>'72e237a2c8662df9648c199242b4e0733c9504f90aa0e2bcd39aa6a441ff7de8','prefix_bytes'=>129,'prefix_sha'=>'84f4a581b43be84bbf3af746ecb0e1170a3c5ad40788eb48e422432915a22f72','heading'=>'HARLEY DAVIDSON XL 883 1200 SPORTSTER 04-06 CLUTCH DERBY CHROME COVER # 34742-04 Please visit our eBay Store for more parts !!!!'],
        5788 => ['sku'=>'285921534872','source_hash'=>'877a7b642f0c72cd0bb7a442b68393524358a0c495bb344bf207ed8d1e3ef107','prefix_bytes'=>82,'prefix_sha'=>'8a8948ae96aabc3ab2cf0340c84188948138e325dc802722113e22a2c0ddb113','heading'=>'HARLEY DAVIDSON XL 883 1200 SPORTSTER 04-06 CLUTCH DERBY CHROME COVER # 34742-04'],
        5899 => ['sku'=>'285921563767','source_hash'=>'4559b94bd780c27e1d5b21fb84082d91d36244adf1818df3d838d869a22f21ac','prefix_bytes'=>79,'prefix_sha'=>'1811da8668d98189ff37a50dd94a61304d901cc0e11e6863e9572640ff96c7a6','heading'=>'KAWASAKI NINJA ZX6R > OIL TUBE / LINE / HOSE + BANJO BOLTS + MORE # 51044-1179'],
        6011 => ['sku'=>'276518879635','source_hash'=>'1a37c6e4e4fba06de9828cb440f97eb905bb62537fa9f1fd60416c02631765a7','prefix_bytes'=>72,'prefix_sha'=>'b4cddd6e310036dbdf8ab12d55c829823fd69111929e7a52b2bacbcba9697475','heading'=>'KAWASAKI NINJA ZX7R SUB FRAME REAR CENTER / TAIL BRACKET OEM 35011-1783'],
        6102 => ['sku'=>'276518879655','source_hash'=>'4bbbc15df710a6b7d819c0f18c0319d87555802efa2d9fba2cbf5f42e08c3772','prefix_bytes'=>75,'prefix_sha'=>'baa25572edb136aae1356e8870be8f8a37d058741adeb8984504c2867e863b24','heading'=>'YAMAHA YZF R6 + SNOW MOBILE MACHINE > THERMOSTAT HOUSING # 5EB-12413-00-00'],
        6148 => ['sku'=>'276518879671','source_hash'=>'4370f1975b2afa1a8171f16d1debd6daee9d817557cfb947483f500e6745a115','prefix_bytes'=>80,'prefix_sha'=>'fb80ec43b99daed8c0fa3fa77312af4f647958095e686bbe1388e8b9369028b0','heading'=>'SUZUKI GSXR 1000 GIXXER < 05 06 > FRONT COWL FAIRING COWLING PANEL BLUE & BLACK'],
    ];

    private static function stripReviewedImportedHeading(array $product, array $rule): string
    {
        $original = (string)($product['description'] ?? '');
        if (($product['source'] ?? null) !== 'ebay' ||
            !in_array($product['is_active'] ?? null, [1, '1'], true) ||
            (string)($product['sku'] ?? '') !== $rule['sku']) return $original;
        try {
            if (!hash_equals($rule['source_hash'], ProductContent::sourceHash($product))) return $original;
        } catch (\JsonException $e) {
            return $original;
        }
        // The byte span and digest are exactly what was inspected on this product.
        // Its normalized text must also match the independent unrelated heading.
        // A distinct line separator is mandatory; no arbitrary mid-line substring.
        $prefix = substr($original, 0, $rule['prefix_bytes']);
        if (strlen($prefix) !== $rule['prefix_bytes'] ||
            !hash_equals($rule['prefix_sha'], hash('sha256', $prefix)) ||
            !preg_match('/(?:\r\n|\n|\r)[\r\n\t ]*\z/D', $prefix)) return $original;
        $heading = trim((string)preg_replace('/[\s\x{00A0}]+/u', ' ', $prefix));
        if ($heading !== $rule['heading']) return $original;
        $remainder = substr($original, strlen($prefix));
        if (trim($remainder) === '') return $original;
        return $remainder;
    }

    /** Effective imported-source copy only. Published reviews retain precedence at callers. */
    public static function sourceStorefrontDescription(array $product): string
    {
        $source = (string)($product['description'] ?? '');
        $id = (string)($product['id'] ?? '');
        if (isset(self::REVIEWED_IMPORTED_HEADINGS[$id])) {
            $source = self::stripReviewedImportedHeading($product, self::REVIEWED_IMPORTED_HEADINGS[$id]);
        }
        return self::cleanSourceShippingInstructions($source, ($product['source'] ?? '') === 'ebay');
    }

    public static function baseUrl(): string
    {
        return self::BASE_URL;
    }

    public static function absoluteUrl($path): string
    {
        $value = trim((string) $path);
        if ($value === '') {
            return self::BASE_URL . '/';
        }

        if (strpos($value, 'https://') === 0) {
            return $value;
        }

        if (strpos($value, 'http://') === 0) {
            return 'https://' . substr($value, strlen('http://'));
        }

        if ($value[0] !== '/') {
            $value = '/' . $value;
        }

        return self::BASE_URL . $value;
    }

    public static function canonicalUrl($path = '/'): string
    {
        $value = trim((string) $path);
        if ($value === '') {
            $value = '/';
        }

        if (strpos($value, 'http://') === 0 || strpos($value, 'https://') === 0) {
            $parts = parse_url($value);
            $value = ($parts['path'] ?? '/')
                . (isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '');
        }

        if ($value[0] !== '/') {
            $value = '/' . $value;
        }

        return self::BASE_URL . $value;
    }

    public static function cleanText($value): string
    {
        $text = html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\xEF\xBF\xBD", '', $text);
        $text = preg_replace('/\s+/u', ' ', $text);

        return trim((string) $text);
    }

    public static function limitText($value, int $maxLength, string $suffix = '...'): string
    {
        $text = self::cleanText($value);
        if (self::length($text) <= $maxLength) {
            return $text;
        }

        $cutLength = max(0, $maxLength - self::length($suffix));
        $truncated = self::substring($text, 0, $cutLength);
        $lastSpace = strrpos($truncated, ' ');
        if ($lastSpace !== false && $lastSpace > 40) {
            $truncated = self::substring($truncated, 0, $lastSpace);
        }

        $trimmed = rtrim($truncated, " \t\n\r\0\x0B-|,.;:");
        return $suffix === '' ? $trimmed : $trimmed . $suffix;
    }

    public static function metaTitle($value): string
    {
        return self::limitText($value, 110, '');
    }

    public static function metaDescription($value): string
    {
        return self::limitText($value, 160, '');
    }

    /**
     * Remove only reviewed marketplace calculator/customer-label and attributed template copy.
     * This source-only presentation cleanup is not an item review or a policy decision.
     * Keep unknown, partial and embedded text; never change published overrides or inventory.
     */
    public static function cleanSourceShippingInstructions($value, bool $isMarketplaceImport = false): string
    {
        $source = (string) $value;
        $paragraphs = [
            'Shipping Costs: We do not set shipping prices. Shipping fees are automatically calculated by the eBay shipping calculator based on package weight, size, and your destination. If you believe you can ship the item cheaper or faster, we are happy to use your own shipping label. In that case, there will be no additional shipping or handling charges from us.',
            'Shipping Costs:We do not set shipping prices. Shipping fees are automatically calculated by the eBay shipping calculator based on package weight, size, and your destination.If you believe you can ship the item cheaper or faster, we are happy to use your own shipping label. In that case, there will be no additional shipping or handling charges from us.',
            'We do NOT set our shipping prices. We simply enter the weight and size , then the Ebay shipping calculator determines the shipping fee due to your destination. If at any time you feel you can get the item shipped cheaper or better we would be completely willing to use your shipping label and there will be no other shipping or handling charges.',
            'We do NOT set our shipping prices. We simply enter the weight and size , then the Ebay shipping calculator determines the shipping fee due to your destination. If at any time you feel you can get the item shipped cheaper or better we would be completely willingto use your shipping label and there will be no other shipping or handling charges.',
            'We do NOT set our shipping prices. We simply enter the weight and size , then the Ebay shipping calculator determines the shipping fee due to your destination. If at anytime you feel you can get the item shipped cheaper or better we would be completely willing to use your shipping label and there will be no other shipping or handling charges.',
            'We do NOT set our shipping prices. We simply enter the weight and size , then the Ebay shipping calculator determines the shipping fee due to your destination. If at any time youfeel you can get the item shipped cheaper or better we would be completely willingto use your shipping label and there will be no other shipping or handling charges.',
            'We do NOT set our shipping prices. We simply enter the weight and size , then the Ebay shipping calculator determines the shipping fee due to your destination. If at anytime you feel you can get the item shipped cheaper or better we would be completelywilling to use your shipping label and there will be no other shipping or handling charges.',
            'We do NOT set our shipping prices. We simply enter the weight and size , then the Ebay shipping calculator determines the shipping fee due to your destination. If at anytime you feel you can get the item shipped cheaper or better we would be completely willing to use your shipping label and there will be no other shipping or handling charges',
        ];
        $newLead = 'These are inexpensive options that help protect against porch pirates, theft, and fraud.';
        $legacyLead = 'These are inexpensive options to help protect you and cut down on porch pirates , theft and fraud. Thank you!!';
        $legacyLeads = [
            $legacyLead,
            $legacyLead.' ((( THIS PRICE IS FOR 1 EACH , BUY ONE OR MORE )))',
            'Buyers will be responsible for all taxes , tariffs , custom fees and any other shipper or government fees imposed.',
        ];
        $literalPattern = static function (string $text): string {
            return str_replace(' ', '[\s\x{00A0}]+', preg_quote($text, '~'));
        };
        $insideQuote = static function (string $prefix) use ($isMarketplaceImport): bool {
            // Decode for inspection only; offsets and returned source bytes stay original.
            $prefix = html_entity_decode($prefix, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $quotePattern = '~&(?:quot|apos);|&#(?:0*34|0*39|x0*22|x0*27);|["“”‘]|(?<![\p{L}\p{N}])[\x{0027}’]|[\x{0027}’](?![\p{L}\p{N}])~iu';
            if (preg_match_all($quotePattern, $prefix, $quotes, PREG_OFFSET_CAPTURE) === false) return true;
            $double = false;
            $single = false;
            foreach ($quotes[0] as [$encoded, $offset]) {
                $quote = html_entity_decode($encoded, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if ($quote === '“') $double = true;
                elseif ($quote === '”') $double = false;
                elseif ($quote === '‘') $single = true;
                elseif ($quote === '’') $single = false;
                elseif ($quote === '"') {
                    // A known imported mechanical dimension such as 63" BLACK
                    // is an inch marker, not an unmatched opening quotation.
                    // Never ignore a closing quote when a quotation is open.
                    if ($isMarketplaceImport && !$double
                        && preg_match('~(?:^|[^\p{L}\p{N}])\d+(?:[./]\d+)?$~u', substr($prefix, 0, $offset))
                        && preg_match('~^[\s\x{00A0},.;/]|^$~u', substr($prefix, $offset + strlen($encoded)))) {
                        continue;
                    }
                    $double = !$double;
                }
                else $single = !$single;
            }
            return $double || $single;
        };
        $cleaned = $source;
        foreach ($paragraphs as $paragraph) {
            // Require its observed template context, not merely a word boundary.
            // This leaves quoted/embedded descriptions and unknown contexts for review.
            $leads = strpos($paragraph, 'Shipping Costs:') === 0 ? [$newLead] : $legacyLeads;
            $contexts = array_map($literalPattern, $leads);
            $leading = '(?:(?<=[.!?])|^)([\s\x{00A0}]*(?:'.implode('|', $contexts).')[\s\x{00A0}]*)';
            $trailing = substr($paragraph, -1) === '.'
                ? '(?=$|[\s\x{00A0}.!?,;:>\)\]]|Shipping Carrier Notice:|PLEASE READ BEFORE ORDERING)'
                : '$';
            $result = preg_replace_callback(
                '~'.$leading.$literalPattern($paragraph).$trailing.'~u',
                static function (array $match) use ($cleaned, $insideQuote): string {
                    return $insideQuote(substr($cleaned, 0, $match[0][1])) ? $match[0][0] : $match[1][0];
                },
                $cleaned, -1, $count, PREG_OFFSET_CAPTURE
            );
            if ($result === null) return $source;
            $cleaned = $result;
        }
        if (!$isMarketplaceImport) return self::cleanText($cleaned) !== '' ? $cleaned : $source;
        // Imported HTML can lose separators between block elements. Only allow
        // that at the reviewed template's element boundaries, never inside its
        // policy sentences. Attribution must be present: a stand-alone return
        // statement, even one with the same fee, is not sufficient evidence.
        $template = implode('[\s\x{00A0}]*', array_map($literalPattern, [
            'Payment',
            'Shipping',
            'Returns',
            'PayPal is the preferred payment method.',
            'We ship every day Monday - Friday.',
            'We hope you will love your purchase, however if you need to return it, we have a 30 day return policy. If the item was ordered by mistake or no fault of ours there is a 20 percent restocking fee.',
            'Powerful eBay listing templates by 3Dsellers',
        ]));
        $international = $literalPattern('>>> INTERNATIONAL CUSTOMERS , If you decide to use eBay International Standard Shipping')
            .'[\s\x{00A0}]*'
            .$literalPattern('PLEASE understand eBay international standard delivery is a Delivered Duties Unpaid (DDU) shipping solution—buyers won’t pay duties and tax at checkout on eBay, but may have to pay the carrier for duties and tax on delivery.');
        foreach ([
            [$template, 'ATTENTION BUYER / CUSTOMER|>>> INTERNATIONAL CUSTOMERS'],
            [$international, 'PLEASE READ BEFORE ORDERING'],
        ] as [$pattern, $next]) {
            // Require a standalone block at a line/statement boundary and a
            // reviewed next-heading boundary if the import joins paragraphs.
            // Quotes, fragments, embedded suffixes and unknown wording survive.
            $leading = '(?:(?<=\n)|(?<=\r)|(?<=[.!?])(?=[\s\x{00A0}])|^)([\s\x{00A0}]*)';
            $trailing = '(?=$|[\s\x{00A0}]|'.$next.')';
            $result = preg_replace_callback(
                '~'.$leading.$pattern.$trailing.'~u',
                static function (array $match) use ($cleaned, $insideQuote): string {
                    return $insideQuote(substr($cleaned, 0, $match[0][1])) ? $match[0][0] : $match[1][0];
                },
                $cleaned, -1, $count, PREG_OFFSET_CAPTURE
            );
            if ($result === null) return $source;
            $cleaned = $result;
        }
        // Unicode whitespace or empty markup is not usable product content.
        return self::cleanText($cleaned) !== '' ? $cleaned : $source;
    }

    public static function cleanProductSeoDescription($value): string
    {
        $text = self::cleanText($value);
        if ($text === '') {
            return '';
        }

        $boilerplatePatterns = [
            '/\bPlease visit our eBay Store for more parts[.!]*/i',
            '/\bFor other [^.!?\r\n]{1,100} parts click here[.!]*/i',
            '/\bVideo will open in new window[.!]*/i',
            '/\bUsing mobile app\?\s*Copy this link into your browser[.!]*/i',
        ];

        $cleaned = preg_replace($boilerplatePatterns, '', $text);
        $cleaned = preg_replace('/\s+/u', ' ', (string) $cleaned);

        return trim((string) $cleaned, " \t\n\r\0\x0B-|,.;:");
    }

    public static function productMetaDescription(string $productName, string $description, ?float $price, array $metaDetails = []): string
    {
        $parts = [];

        $name = self::cleanText($productName);
        if ($name !== '') {
            $parts[] = $name . '.';
        }

        $detailParts = [];
        foreach ($metaDetails as $detail) {
            $cleanDetail = self::cleanText($detail);
            if ($cleanDetail === '' || in_array($cleanDetail, $detailParts, true)) {
                continue;
            }

            $detailParts[] = $cleanDetail;
            if (count($detailParts) >= 2) {
                break;
            }
        }

        if ($detailParts !== []) {
            $parts[] = implode(' ', $detailParts) . '.';
        }

        if ($price !== null) {
            $parts[] = 'Price: $' . number_format($price, 2) . '.';
        }

        $cleanDescription = self::cleanProductSeoDescription($description);
        if ($cleanDescription !== '') {
            $parts[] = $cleanDescription;
        }

        return self::metaDescription(implode(' ', $parts));
    }

    public static function productSlug(array $product): string
    {
    $source = self::slug(self::cleanText($product['name'] ?? ''), 80);
    return $source !== '' ? $source : 'part';
    }

    public static function slug($value, int $maxLength = 80): string
    {
    $source = self::cleanText($value);
    $source = strtolower($source);
    $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $source);
    if ($ascii !== false) {
            $source = $ascii;
        }

    $source = preg_replace('/[^a-z0-9]+/', '-', $source);
    $source = trim((string) $source, '-');
    $source = self::limitSlug($source, $maxLength);

    return $source;
    }

    public static function productUrl(array $product): string
    {
        $id = rawurlencode((string) ($product['id'] ?? ''));
        if ($id === '') {
            return self::canonicalUrl('/products');
        }

        return self::canonicalUrl('/product/' . $id . '/' . self::productSlug($product));
    }

    public static function schemaJson(array $schema): string
    {
        return (string) json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }

    public static function schemaJsonString(string $schema): string
    {
        $decoded = json_decode($schema);
        if (json_last_error() !== JSON_ERROR_NONE || (!is_object($decoded) && !is_array($decoded))) {
            return '';
        }

        // In valid JSON these characters occur only inside strings. Escape
        // them without re-encoding objects or rounding raw number tokens.
        return str_replace(['<', '>', '&', "'"], ['\\u003C', '\\u003E', '\\u0026', '\\u0027'], $schema);
    }

    public static function organizationSchema(array $config = []): array
    {
        $site = isset($config['site']) && is_array($config['site']) ? $config['site'] : [];

        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'Organization',
            'name' => self::cleanText($site['name'] ?? 'Flip and Strip'),
            'url' => self::BASE_URL,
            'logo' => self::absoluteUrl('/gallery/hero-image.png?v=20261016'),
            'description' => 'Quality motorcycle, ATV/UTV, boat, and automotive parts from top brands.',
            'sameAs' => [
                'https://www.facebook.com/FLIPANDSTRIPMOTORCYCLES/',
            ],
        ];

        if (!empty($site['email'])) {
            $schema['email'] = self::cleanText($site['email']);
        }

        if (!empty($site['phone'])) {
            $schema['telephone'] = self::cleanText($site['phone']);
        }

        return $schema;
    }

    public static function breadcrumbSchema(array $items): array
    {
        $elements = [];
        $position = 1;

        foreach ($items as $item) {
            $name = self::cleanText($item['name'] ?? '');
            if ($name === '') {
                continue;
            }

            $entry = [
                '@type' => 'ListItem',
                'position' => $position++,
                'name' => $name,
            ];

            if (!empty($item['url'])) {
                $entry['item'] = self::absoluteUrl($item['url']);
            }

            $elements[] = $entry;
        }

        return [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => $elements,
        ];
    }

    public static function productSchema(array $product, array $images, ?array $priceInfo, string $canonicalUrl, string $description, $categoryPath = null): array
    {
        $imageUrls = [];
        foreach ($images as $image) {
            // An absent photo is not an image of the site homepage.
            if (!is_string($image) || trim($image) === '') continue;
            $image = trim($image);
            // Keep supplied HTTPS references (including scheme case) intact;
            // HTTP retains the existing upgrade to HTTPS for image metadata.
            $imageUrl = preg_match('#^https://#i', $image) ? $image
                : (preg_match('#^http://#i', $image) ? 'https://' . substr($image, 7) : self::absoluteUrl($image));
            if (!in_array($imageUrl, $imageUrls, true)) {
                $imageUrls[] = $imageUrl;
            }
        }

        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            'name' => self::cleanText($product['name'] ?? ''),
            'image' => $imageUrls,
            'description' => self::limitText($product['storefront_description'] ?? $description, 5000, ''),
            'sku' => self::cleanText($product['sku'] ?? ($product['id'] ?? '')),
        ];

        if ($priceInfo !== null) {
            $schema['offers'] = [
                '@type' => 'Offer',
                'url' => $canonicalUrl,
                'priceCurrency' => 'USD',
                'price' => number_format((float) ($priceInfo['effective_price'] ?? $product['price'] ?? 0), 2, '.', ''),
                'availability' => ((int) ($product['quantity'] ?? 0) > 0) ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
                'itemCondition' => self::itemConditionUrl($product['condition_name'] ?? ''),
            'seller' => [
                '@type' => 'Organization',
                'name' => 'Flip and Strip',
            ],
            'hasMerchantReturnPolicy' => self::merchantReturnPolicySchema($product),
            ];
        }

    if ($priceInfo !== null && ShippingRules::productQualifiesForFreeShipping($product)) {
    $schema['offers']['shippingDetails'] = [
    '@type' => 'OfferShippingDetails',
    'shippingDestination' => [
    '@type' => 'DefinedRegion',
    'addressCountry' => 'US',
    'addressRegion' => self::continentalUsRegions(),
    ],
    'shippingRate' => [
    '@type' => 'MonetaryAmount',
    'value' => '0.00',
    'currency' => 'USD',
    ],
    ];
    }

    $identifiers = ProductIdentifierOutput::forProduct(
        $product,
        self::cleanText($product['manufacturer'] ?? ''),
        ProductCondition::merchantMpn($product['model'] ?? '')
    );
    $brand = $identifiers['brand'];
        if ($brand !== '') {
            $schema['brand'] = [
                '@type' => 'Brand',
                'name' => $brand,
            ];
        }

        $mpn = $identifiers['mpn'];
        if ($mpn !== '') {
            $schema['mpn'] = $mpn;
        }

        $category = self::cleanText($categoryPath ?? ($product['category'] ?? ''));
        if ($category !== '') {
            $schema['category'] = $category;
        }

        return self::filterEmpty($schema);
    }

    public static function collectionPageSchema(string $name, string $description, string $canonicalUrl): array
    {
        return [
            '@context' => 'https://schema.org',
            '@type' => 'CollectionPage',
            'name' => self::cleanText($name),
            'description' => self::cleanText($description),
            'url' => $canonicalUrl,
        ];
    }

    public static function itemListSchema(array $products): array
    {
        $elements = [];
        $position = 1;

        foreach ($products as $product) {
            if (empty($product['id']) || empty($product['name'])) {
                continue;
            }

            $elements[] = [
                '@type' => 'ListItem',
                'position' => $position++,
                'url' => self::productUrl($product),
                'name' => self::cleanText($product['name']),
            ];
        }

    return [
    '@context' => 'https://schema.org',
    '@type' => 'ItemList',
    'itemListElement' => $elements,
    ];
    }

    private static function continentalUsRegions(): array
    {
        return [
            'AL', 'AZ', 'AR', 'CA', 'CO', 'CT', 'DE', 'DC', 'FL', 'GA',
    'ID', 'IL', 'IN', 'IA', 'KS', 'KY', 'LA', 'ME', 'MD', 'MA',
    'MI', 'MN', 'MS', 'MO', 'MT', 'NE', 'NV', 'NH', 'NJ', 'NM',
    'NY', 'NC', 'ND', 'OH', 'OK', 'OR', 'PA', 'RI', 'SC', 'SD',
    'TN', 'TX', 'UT', 'VT', 'VA', 'WA', 'WV', 'WI', 'WY',
        ];
    }

    private static function merchantReturnPolicySchema(array $product): array
    {
        $policy = ReviewedProductFacts::returnPolicy($product);
        if ($policy === 'review_required') return [];
        if ($policy === 'final_sale') {
            return [
                '@type' => 'MerchantReturnPolicy',
                'applicableCountry' => 'US',
                'returnPolicyCategory' => 'https://schema.org/MerchantReturnNotPermitted',
            ];
        }
        return [
            '@type' => 'MerchantReturnPolicy',
            'applicableCountry' => 'US',
            'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow',
            'merchantReturnDays' => self::RETURN_POLICY_DAYS,
            'returnMethod' => 'https://schema.org/ReturnByMail',
        ];
    }

    private static function itemConditionUrl($condition): string
    {
        return ProductCondition::schema($condition);
    }

    private static function filterEmpty(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $item = self::filterEmpty($item);
            }

            if ($item === '' || $item === null || $item === []) {
                unset($value[$key]);
                continue;
            }

            $value[$key] = $item;
        }

        return $value;
    }

    private static function limitSlug(string $slug, int $maxLength): string
    {
        if (strlen($slug) <= $maxLength) {
            return $slug;
        }

        $truncated = substr($slug, 0, $maxLength);
        $lastDash = strrpos($truncated, '-');
        if ($lastDash !== false && $lastDash > 30) {
            $truncated = substr($truncated, 0, $lastDash);
        }

        return trim($truncated, '-');
    }

    private static function length(string $text): int
    {
        return function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
    }

    private static function substring(string $text, int $start, int $length): string
    {
        return function_exists('mb_substr') ? mb_substr($text, $start, $length, 'UTF-8') : substr($text, $start, $length);
    }
}
