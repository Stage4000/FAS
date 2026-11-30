<?php
/**
 * Coupon Model
 * Handles coupon/discount code operations
 */

namespace FAS\Models;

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
    public function validateCoupon($code, $subtotal = 0)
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
        
        $discount = $this->calculateDiscount($coupon, $subtotal);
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
