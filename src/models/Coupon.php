<?php
/**
 * Coupon Model
 * Handles coupon/discount code operations
 */

namespace FAS\Models;

use FAS\Showcase\ShowcaseRewardCode;
require_once __DIR__.'/../showcase/ShowcaseRewardCode.php';

class Coupon
{
    private $db;
    
    public function __construct($db)
    {
        $this->db = $db;
    }
    
    /**
     * Validate and get coupon by code
     */
    public function validateCoupon($code, $subtotal = 0, ?int $regularCents = null)
    {
        // Public coupon previews may contain malformed JSON subtotal values.
        // Reject them before comparisons/arithmetic can throw or produce INF/NAN.
        if (!is_numeric($subtotal) || !is_finite((float)$subtotal) || (float)$subtotal < 0) {
            return ['valid' => false, 'message' => 'Invalid subtotal'];
        }
        // Current admin writers normalize expiry to UTC. Compare with the same
        // clock regardless of the site's display timezone.
        $now = gmdate('Y-m-d H:i:s');

        $sql = "SELECT * FROM coupons
                WHERE code = ?
                AND is_active = 1
                AND (expires_at IS NULL OR expires_at > ?)
                AND (max_uses IS NULL OR times_used < max_uses)";
        
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$code, $now]);
        $coupon = $stmt->fetch(\PDO::FETCH_ASSOC);
        
        if (!$coupon) {
            return ['valid' => false, 'message' => 'Invalid or expired coupon code'];
        }
        
        // Check minimum purchase
        if ($subtotal < $coupon['minimum_purchase']) {
            return [
                'valid' => false, 
                'message' => 'Minimum purchase of $' . number_format($coupon['minimum_purchase'], 2) . ' required'
            ];
        }
        
        if (ShowcaseRewardCode::matches($coupon['code'])) {
            if ($coupon['discount_type'] !== 'percentage' || (float)$coupon['discount_value'] !== 5.0
                || (int)$coupon['max_uses'] !== 1 || empty($coupon['expires_at'])
                || !$this->isIssuedReward($coupon)) {
                return ['valid' => false, 'message' => 'Invalid or expired coupon code'];
            }
            if ($regularCents === null || $regularCents <= 0 || $regularCents > round($subtotal * 100)) {
                return ['valid' => false, 'message' => 'This reward applies to regular-price merchandise only.'];
            }
            $discount = intdiv($regularCents + 10, 20) / 100;
            if ($discount <= 0) {
                return ['valid' => false, 'message' => 'The eligible merchandise total is too small for this reward.'];
            }
        } else {
            $discount = $this->calculateDiscount($coupon, $subtotal);
        }
        // Even finite inputs can overflow during percentage multiplication.
        if (!is_finite((float)$discount)) {
            return ['valid' => false, 'message' => 'Invalid coupon discount'];
        }
        return [
            'valid' => true,
            'coupon' => $coupon,
            'discount' => $discount
        ];
    }

    private function isIssuedReward(array $coupon): bool
    {
        try {
            $stmt = $this->db->prepare('SELECT issued_at FROM main.showcase_reward_issues
                WHERE coupon_id = ? AND reserved_order_id IS NULL');
            $stmt->execute([$coupon['id']]);
            $issuedAt = $stmt->fetchColumn();
            return $issuedAt !== false && (int)$issuedAt > 0
                && $coupon['expires_at'] === gmdate('Y-m-d H:i:s', (int)$issuedAt + 30 * 86400);
        } catch (\PDOException $e) {
            // A store without an issuance ledger cannot redeem an individual reward.
            return false;
        }
    }

    /** Claim an eligible reward inside the transaction that creates its order. */
    public function reserveReward(string $code, int $orderId): bool
    {
        if (!ShowcaseRewardCode::matches($code)) {
            return true;
        }
        $this->requireRewardTransaction($orderId);
        $stmt = $this->db->prepare("UPDATE main.showcase_reward_issues SET reserved_order_id = ?
            WHERE (reserved_order_id IS NULL OR reserved_order_id = ?)
              AND EXISTS (SELECT 1 FROM main.coupons c
                  WHERE c.id = showcase_reward_issues.coupon_id AND c.code = ?
                    AND c.is_active = 1 AND c.times_used = 0 AND c.max_uses = 1
                    AND c.discount_type = 'percentage' AND c.discount_value = 5
                    AND c.expires_at > ?
                    AND c.expires_at = datetime(showcase_reward_issues.issued_at + 2592000, 'unixepoch'))");
        $stmt->execute([$orderId, $orderId, $code, gmdate('Y-m-d H:i:s')]);
        return $stmt->rowCount() === 1;
    }

    /** Record use by the reserved order once its payment is confirmed. */
    public function consumeReward(string $code, int $orderId): bool
    {
        if (!ShowcaseRewardCode::matches($code)) {
            return true;
        }
        $this->requireRewardTransaction($orderId);
        $stmt = $this->db->prepare('UPDATE main.coupons SET times_used = 1
            WHERE code = ? AND times_used IN (0, 1)
              AND id IN (SELECT coupon_id FROM main.showcase_reward_issues WHERE reserved_order_id = ?)');
        $stmt->execute([$code, $orderId]);
        return $stmt->rowCount() === 1;
    }

    /** Release only after the checkout caller has ruled out a payable attempt. */
    public function releaseReward(string $code, int $orderId): bool
    {
        if (!ShowcaseRewardCode::matches($code)) {
            return true;
        }
        $this->requireRewardTransaction($orderId);
        $stmt = $this->db->prepare('UPDATE main.showcase_reward_issues SET reserved_order_id = NULL
            WHERE (reserved_order_id IS NULL OR reserved_order_id = ?)
              AND coupon_id IN (SELECT id FROM main.coupons WHERE code = ? AND times_used = 0)');
        $stmt->execute([$orderId, $code]);
        return $stmt->rowCount() === 1;
    }

    private function requireRewardTransaction(int $orderId): void
    {
        if ($orderId < 1 || !$this->db->inTransaction()) {
            throw new \LogicException('Reward changes require an order transaction.');
        }
    }
    
    /**
     * Calculate discount amount
     */
    public function calculateDiscount($coupon, $subtotal)
    {
        if ($coupon['discount_type'] === 'percentage') {
            return ($subtotal * $coupon['discount_value']) / 100;
        } else {
            return min($coupon['discount_value'], $subtotal);
        }
    }
    
    /**
     * Increment coupon usage
     */
    public function incrementUsage($code)
    {
        if (is_string($code) && ShowcaseRewardCode::matches($code)) {
            return false;
        }
        $sql = "UPDATE coupons SET times_used = times_used + 1 WHERE code = ?";
        $stmt = $this->db->prepare($sql);
        return $stmt->execute([$code]);
    }
    
    /**
     * Get all coupons for admin
     */
    public function getAll()
    {
        $sql = "SELECT * FROM coupons ORDER BY created_at DESC";
        $stmt = $this->db->query($sql);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
    
    /**
     * Create new coupon
     */
    public function create($data)
    {
        $sql = "INSERT INTO coupons (code, description, discount_type, discount_value, 
                minimum_purchase, max_uses, expires_at, is_active) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)";
        
        $stmt = $this->db->prepare($sql);
        return $stmt->execute([
            strtoupper($data['code']),
            $data['description'],
            $data['discount_type'],
            $data['discount_value'],
            $data['minimum_purchase'] ?? 0,
            !empty($data['max_uses']) ? $data['max_uses'] : null,
            !empty($data['expires_at']) ? $data['expires_at'] : null,
            $data['is_active'] ?? 1
        ]);
    }
    
    /**
     * Update coupon
     */
    public function update($id, $data, bool $preserveExpiry = false)
    {
        $sql = "UPDATE coupons SET 
                description = ?, 
                discount_type = ?, 
                discount_value = ?, 
                minimum_purchase = ?, 
                max_uses = ?, 
                expires_at = CASE WHEN ? THEN expires_at ELSE ? END,
                is_active = ? 
                WHERE id = ?";
        
        $stmt = $this->db->prepare($sql);
        return $stmt->execute([
            $data['description'],
            $data['discount_type'],
            $data['discount_value'],
            $data['minimum_purchase'] ?? 0,
            !empty($data['max_uses']) ? $data['max_uses'] : null,
            $preserveExpiry ? 1 : 0,
            !empty($data['expires_at']) ? $data['expires_at'] : null,
            $data['is_active'] ?? 1,
            $id
        ]);
    }
    
    /**
     * Delete coupon
     */
    public function delete($id)
    {
        $sql = "DELETE FROM coupons WHERE id = ?";
        $stmt = $this->db->prepare($sql);
        return $stmt->execute([$id]);
    }
    
    /**
     * Get coupon by ID
     */
    public function getById($id)
    {
        $sql = "SELECT * FROM coupons WHERE id = ?";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$id]);
        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    /**
     * Get coupon by code.
     */
    public function getByCode($code)
    {
        $sql = "SELECT * FROM coupons WHERE code = ?";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([strtoupper((string)$code)]);
        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }
}
