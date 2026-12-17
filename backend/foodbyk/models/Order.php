<?php

class Order extends Model {

protected static string $table = 'orders';
private ?int $commissionConfigRevisionSnapshot = null;
private ?string $commissionStatusSnapshot = null;
private ?int $commissionRateBpsSnapshot = null;
private ?int $baseSubtotalCentsSnapshot = null;
private ?int $commissionGrossCentsSnapshot = null;
private ?int $whatsappCostCentsSnapshot = null;
private ?int $emailCostCentsSnapshot = null;
private ?int $payfastPercentBpsSnapshot = null;
private ?int $payfastFixedFeeCentsSnapshot = null;
private ?string $commissionSourceSnapshot = null;
private ?string $pricingModeSnapshot = null;
private ?string $pricingAlgorithmVersionSnapshot = null;
private ?int $discountedBaseSubtotalCentsSnapshot = null;
private ?int $pricingPromotionDiscountCentsSnapshot = null;
private ?int $pricingLoyaltyDiscountCentsSnapshot = null;

const TYPE_COLLECTION = 'collection';
const TYPE_DELIVERY   = 'delivery';

const STATUS_SUBMITTED      = 'submitted';
const STATUS_ACCEPTED       = 'accepted';
const STATUS_ADJUSTED       = 'adjusted';
const STATUS_DECLINED       = 'declined';
const STATUS_CHARGE_PENDING = 'charge_pending';
const STATUS_PAID           = 'paid';
const STATUS_PAYMENT_FAILED = 'payment_failed';
const STATUS_CANCELLED      = 'cancelled';
const STATUS_PREPARING      = 'preparing';
const STATUS_READY          = 'ready';
const STATUS_COMPLETED      = 'completed';

public const ALLOWED_TRANSITIONS = [
    self::STATUS_SUBMITTED      => [self::STATUS_ACCEPTED, self::STATUS_ADJUSTED, self::STATUS_DECLINED, self::STATUS_CANCELLED],
    self::STATUS_ACCEPTED       => [self::STATUS_CHARGE_PENDING, self::STATUS_CANCELLED],
    self::STATUS_ADJUSTED       => [self::STATUS_CHARGE_PENDING, self::STATUS_CANCELLED],
    self::STATUS_CHARGE_PENDING => [self::STATUS_PAID, self::STATUS_PAYMENT_FAILED],
    self::STATUS_PAYMENT_FAILED => [self::STATUS_CHARGE_PENDING, self::STATUS_CANCELLED],
    // Paid orders can only move forward; refunds are handled outside the app.
    self::STATUS_PAID           => [self::STATUS_PREPARING],
    self::STATUS_PREPARING      => [self::STATUS_READY],
    self::STATUS_READY          => [self::STATUS_COMPLETED],
];

public function __construct(
    public int     $customer_id             = 0,
    public ?int    $staff_id                = null,
    public string  $fulfilment_type         = self::TYPE_COLLECTION,
    public string  $status                  = self::STATUS_SUBMITTED,
    public ?string $requested_window_start  = null,
    public ?string $requested_window_end    = null,
    public ?string $confirmed_window_start  = null,
    public ?string $confirmed_window_end    = null,
    public ?string $decline_reason          = null,
    public ?string $cancel_reason           = null,
    public ?int    $promotion_id            = null,
    public float   $locked_discount         = 0.0,
    public float   $loyalty_points_redeemed = 0.0,
    public float   $loyalty_points_refunded = 0.0,
    public float   $loyalty_points_earned   = 0.0,
    public float   $subtotal                = 0.0,
    public float   $service_fee_amount      = 0.0,
    public ?int    $address_id              = null,
    public float   $distance_km             = 0.0,
    public float   $delivery_fee            = 0.0,
    public ?string $created_at              = null,
    public ?string $updated_at              = null,
    public ?string $pricing_mode            = null
) {}

public function total(): float {
    if ($this->pricingModeSnapshot === BasketPricingService::MODE_BASKET_COST_RECOVERY) {
        return round(max(0.0, $this->subtotal + $this->service_fee_amount + $this->delivery_fee), 2);
    }
    $loyaltyDiscount = max(0.0, $this->loyalty_points_redeemed - $this->loyalty_points_refunded);
    return round(max(0.0, $this->subtotal + $this->delivery_fee - $this->locked_discount - $loyaltyDiscount), 2);
}

public function setCommissionSnapshot(
    int $configRevision,
    string $status,
    int $rateBps,
    int $baseSubtotalCents,
    int $commissionGrossCents,
    int $whatsappCostCents,
    int $payfastPercentBps,
    int $payfastFixedFeeCents,
    string $source,
    int $emailCostCents = 0,
    string $pricingMode = BasketPricingService::MODE_FLAT_COMMISSION,
    ?string $pricingAlgorithmVersion = null,
    ?int $discountedBaseSubtotalCents = null,
    int $pricingPromotionDiscountCents = 0,
    int $pricingLoyaltyDiscountCents = 0
): void {
    $this->commissionConfigRevisionSnapshot = $configRevision;
    $this->commissionStatusSnapshot = $status;
    $this->commissionRateBpsSnapshot = $rateBps;
    $this->baseSubtotalCentsSnapshot = $baseSubtotalCents;
    $this->commissionGrossCentsSnapshot = $commissionGrossCents;
    $this->whatsappCostCentsSnapshot = $whatsappCostCents;
    $this->emailCostCentsSnapshot = $emailCostCents;
    $this->payfastPercentBpsSnapshot = $payfastPercentBps;
    $this->payfastFixedFeeCentsSnapshot = $payfastFixedFeeCents;
    $this->commissionSourceSnapshot = $source;
    $this->pricingModeSnapshot = $pricingMode;
    $this->pricing_mode = $pricingMode;
    $this->pricingAlgorithmVersionSnapshot = $pricingAlgorithmVersion;
    $this->discountedBaseSubtotalCentsSnapshot = $discountedBaseSubtotalCents;
    $this->pricingPromotionDiscountCentsSnapshot = $pricingPromotionDiscountCents;
    $this->pricingLoyaltyDiscountCentsSnapshot = $pricingLoyaltyDiscountCents;
}

public function pricingModeSnapshot(): ?string {
    return $this->pricingModeSnapshot;
}

public function usesBasketCostRecovery(): bool {
    return $this->pricingModeSnapshot === BasketPricingService::MODE_BASKET_COST_RECOVERY;
}

public function basketPricingAssumptions(): array {
    return [
        'pricing_mode' => $this->pricingModeSnapshot ?? BasketPricingService::MODE_FLAT_COMMISSION,
        'algorithm_version' => $this->pricingAlgorithmVersionSnapshot,
        'payfast_percent_bps' => $this->payfastPercentBpsSnapshot ?? 0,
        'payfast_fixed_fee_cents' => $this->payfastFixedFeeCentsSnapshot ?? 0,
        'whatsapp_cost_cents' => $this->whatsappCostCentsSnapshot ?? 0,
        'config_revision' => $this->commissionConfigRevisionSnapshot ?? 0,
        'commission_rate_bps' => $this->commissionRateBpsSnapshot ?? 0,
    ];
}

public function payfastCostAssumptions(): array {
    return [
        'percent_bps' => $this->payfastPercentBpsSnapshot ?? 0,
        'fixed_fee_cents' => $this->payfastFixedFeeCentsSnapshot ?? 0,
        'source' => $this->commissionSourceSnapshot ?? 'launch_assumption',
        'snapshot_available' => $this->commissionConfigRevisionSnapshot !== null,
    ];
}

public function commissionRateBpsSnapshot(): int {
    return $this->commissionRateBpsSnapshot ?? 0;
}

public function sellingPriceCentsForSnapshot(int $basePriceCents): int {
    if ($this->commissionStatusSnapshot !== 'active') return $basePriceCents;
    if ($this->pricingModeSnapshot === BasketPricingService::MODE_BASKET_COST_RECOVERY
        && $this->pricingAlgorithmVersionSnapshot !== BasketPricingService::HYBRID_ALGORITHM_VERSION) {
        return $basePriceCents;
    }
    return CommissionService::calculateSellingPriceCents(
        $basePriceCents,
        $this->commissionRateBpsSnapshot ?? 0
    );
}

public function updateCommissionTotals(int $baseSubtotalCents, int $commissionGrossCents): void {
    $this->baseSubtotalCentsSnapshot = $baseSubtotalCents;
    $this->commissionGrossCentsSnapshot = $commissionGrossCents;
}

public function updateBasketPricingTotals(
    int $baseSubtotalCents,
    int $recoveryCents,
    int $discountedSubtotalCents,
    int $promotionDiscountCents,
    int $loyaltyDiscountCents
): void {
    if (!$this->usesBasketCostRecovery()) {
        throw new LogicException('Basket pricing snapshots can only be updated for basket-priced orders.');
    }
    $this->baseSubtotalCentsSnapshot = $baseSubtotalCents;
    $this->commissionGrossCentsSnapshot = $recoveryCents;
    $this->discountedBaseSubtotalCentsSnapshot = $discountedSubtotalCents;
    $this->pricingPromotionDiscountCentsSnapshot = $promotionDiscountCents;
    $this->pricingLoyaltyDiscountCentsSnapshot = $loyaltyDiscountCents;
    $this->pricing_mode = BasketPricingService::MODE_BASKET_COST_RECOVERY;
}

public function isDelivery(): bool {
    return $this->fulfilment_type === self::TYPE_DELIVERY;
}

public function isCollection(): bool {
    return $this->fulfilment_type === self::TYPE_COLLECTION;
}

public function canTransitionTo(string $newStatus): bool {
    return in_array($newStatus, self::ALLOWED_TRANSITIONS[$this->status] ?? [], true);
}

public function getItems(): array {
    return OrderItem::findBy('order_id', $this->id);
}

public function getPayment(): ?Payment {
    return Payment::findOneBy('order_id', $this->id);
}

public function getCustomer(): ?Customer {
    return Customer::findCustomerById($this->customer_id);
}

public function getAddress(): ?Address {
    return $this->address_id ? Address::findById($this->address_id) : null;
}

public static function findById(int $id): ?static {
    return parent::findById($id);
}

public static function lockById(int $id): ?static {
    $db   = Database::getConnection();
    $stmt = $db->prepare("SELECT * FROM `orders` WHERE id = ? FOR UPDATE");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ? static::fromRow($row) : null;
    
}
    public static function countActiveForSlot(string $windowStart): int {
        $db = Database::getConnection();
        $stmt = $db->prepare(
            "SELECT COUNT(*) FROM `orders`
             WHERE COALESCE(confirmed_window_start, requested_window_start) = ?
               AND status NOT IN (?, ?)"
        );
        $stmt->execute([$windowStart, self::STATUS_DECLINED, self::STATUS_CANCELLED]);
        return (int) $stmt->fetchColumn();
    }

    // Call this inside SlotService::reserveCapacityLocked(), which serializes
    // reservations by locking the single business_settings row.
    public static function countActiveForSlotLocked(string $windowStart, ?int $excludeOrderId = null): int {
        $db = Database::getConnection();
        $sql =
            "SELECT id FROM `orders`
             WHERE COALESCE(confirmed_window_start, requested_window_start) = ?
               AND status NOT IN (?, ?)";
        $params = [
            $windowStart,
            self::STATUS_DECLINED,
            self::STATUS_CANCELLED,
        ];
        if ($excludeOrderId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $excludeOrderId;
        }
        // A locking read is a current read in MySQL REPEATABLE READ. A plain
        // COUNT can keep using a snapshot taken before waiting on the settings
        // row lock, allowing a concurrent checkout to miss the committed order.
        $sql .= ' ORDER BY id FOR UPDATE';
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return count($stmt->fetchAll(PDO::FETCH_COLUMN));
    }

protected function toArray(): array {
    return [
        'customer_id'             => $this->customer_id,
        'staff_id'                => $this->staff_id,
        'fulfilment_type'         => $this->fulfilment_type,
        'status'                  => $this->status,
        'requested_window_start'  => $this->requested_window_start,
        'requested_window_end'    => $this->requested_window_end,
        'confirmed_window_start'  => $this->confirmed_window_start,
        'confirmed_window_end'    => $this->confirmed_window_end,
        'decline_reason'          => $this->decline_reason,
        'cancel_reason'           => $this->cancel_reason,
        'promotion_id'            => $this->promotion_id,
        'locked_discount'         => $this->locked_discount,
        'loyalty_points_redeemed' => $this->loyalty_points_redeemed,
        'loyalty_points_refunded' => $this->loyalty_points_refunded,
        'loyalty_points_earned'   => $this->loyalty_points_earned,
        'subtotal'                => $this->subtotal,
        'service_fee_amount'      => $this->service_fee_amount,
        'address_id'              => $this->address_id,
        'distance_km'             => $this->distance_km,
        'delivery_fee'            => $this->delivery_fee,
        'commission_config_revision' => $this->commissionConfigRevisionSnapshot,
        'commission_status'        => $this->commissionStatusSnapshot,
        'pricing_mode'             => $this->pricingModeSnapshot,
        'pricing_algorithm_version' => $this->pricingAlgorithmVersionSnapshot,
        'commission_rate_bps'      => $this->commissionRateBpsSnapshot,
        'base_subtotal'            => $this->baseSubtotalCentsSnapshot === null ? null : CommissionService::formatCents($this->baseSubtotalCentsSnapshot),
        'discounted_base_subtotal' => $this->discountedBaseSubtotalCentsSnapshot === null ? null : CommissionService::formatCents($this->discountedBaseSubtotalCentsSnapshot),
        'commission_gross_amount'  => $this->commissionGrossCentsSnapshot === null ? null : CommissionService::formatCents($this->commissionGrossCentsSnapshot),
        'pricing_promotion_discount' => $this->pricingPromotionDiscountCentsSnapshot === null ? null : CommissionService::formatCents($this->pricingPromotionDiscountCentsSnapshot),
        'pricing_loyalty_discount' => $this->pricingLoyaltyDiscountCentsSnapshot === null ? null : CommissionService::formatCents($this->pricingLoyaltyDiscountCentsSnapshot),
        'commission_whatsapp_cost_estimate' => $this->whatsappCostCentsSnapshot === null ? null : CommissionService::formatCents($this->whatsappCostCentsSnapshot),
        'commission_email_cost_estimate' => $this->emailCostCentsSnapshot === null ? null : CommissionService::formatCents($this->emailCostCentsSnapshot),
        'commission_payfast_percent_bps' => $this->payfastPercentBpsSnapshot,
        'commission_payfast_fixed_fee_cents' => $this->payfastFixedFeeCentsSnapshot,
        'commission_source'        => $this->commissionSourceSnapshot,
    ];
}

protected static function fromRow(array $row): static {
    $o                         = new static();
    $o->id                     = (int) $row['id'];
    $o->customer_id            = (int) $row['customer_id'];
    $o->staff_id               = isset($row['staff_id']) ? (int) $row['staff_id'] : null;
    $o->fulfilment_type        = $row['fulfilment_type'];
    $o->status                 = $row['status'];
    $o->requested_window_start = $row['requested_window_start'] ?? null;
    $o->requested_window_end   = $row['requested_window_end'] ?? null;
    $o->confirmed_window_start = $row['confirmed_window_start'] ?? null;
    $o->confirmed_window_end   = $row['confirmed_window_end'] ?? null;
    $o->decline_reason         = $row['decline_reason'] ?? null;
    $o->cancel_reason          = $row['cancel_reason'] ?? null;
    $o->promotion_id           = isset($row['promotion_id']) ? (int) $row['promotion_id'] : null;
    $o->locked_discount        = (float) ($row['locked_discount'] ?? 0);
    $o->loyalty_points_redeemed = (float) ($row['loyalty_points_redeemed'] ?? 0);
    $o->loyalty_points_refunded = (float) ($row['loyalty_points_refunded'] ?? 0);
    $o->loyalty_points_earned  = (float) ($row['loyalty_points_earned'] ?? 0);
    $o->subtotal               = (float) ($row['subtotal'] ?? 0);
    $o->service_fee_amount     = (float) ($row['service_fee_amount'] ?? 0);
    $o->address_id             = isset($row['address_id']) ? (int) $row['address_id'] : null;
    $o->distance_km            = (float) ($row['distance_km'] ?? 0);
    $o->delivery_fee           = (float) ($row['delivery_fee'] ?? 0);
    $o->commissionConfigRevisionSnapshot = isset($row['commission_config_revision']) ? (int) $row['commission_config_revision'] : null;
    $o->commissionStatusSnapshot = isset($row['commission_status']) ? (string) $row['commission_status'] : null;
    $o->pricingModeSnapshot = isset($row['pricing_mode']) ? (string) $row['pricing_mode'] : null;
    $o->pricing_mode = $o->pricingModeSnapshot;
    $o->pricingAlgorithmVersionSnapshot = isset($row['pricing_algorithm_version']) ? (string) $row['pricing_algorithm_version'] : null;
    $o->commissionRateBpsSnapshot = isset($row['commission_rate_bps']) ? (int) $row['commission_rate_bps'] : null;
    $o->baseSubtotalCentsSnapshot = isset($row['base_subtotal']) ? CommissionService::moneyToCents($row['base_subtotal']) : null;
    $o->discountedBaseSubtotalCentsSnapshot = isset($row['discounted_base_subtotal']) ? CommissionService::moneyToCents($row['discounted_base_subtotal']) : null;
    $o->commissionGrossCentsSnapshot = isset($row['commission_gross_amount']) ? CommissionService::moneyToCents($row['commission_gross_amount']) : null;
    $o->pricingPromotionDiscountCentsSnapshot = isset($row['pricing_promotion_discount']) ? CommissionService::moneyToCents($row['pricing_promotion_discount']) : null;
    $o->pricingLoyaltyDiscountCentsSnapshot = isset($row['pricing_loyalty_discount']) ? CommissionService::moneyToCents($row['pricing_loyalty_discount']) : null;
    $o->whatsappCostCentsSnapshot = isset($row['commission_whatsapp_cost_estimate']) ? CommissionService::moneyToCents($row['commission_whatsapp_cost_estimate']) : null;
    $o->emailCostCentsSnapshot = isset($row['commission_email_cost_estimate']) ? CommissionService::moneyToCents($row['commission_email_cost_estimate']) : null;
    $o->payfastPercentBpsSnapshot = isset($row['commission_payfast_percent_bps']) ? (int) $row['commission_payfast_percent_bps'] : null;
    $o->payfastFixedFeeCentsSnapshot = isset($row['commission_payfast_fixed_fee_cents']) ? (int) $row['commission_payfast_fixed_fee_cents'] : null;
    $o->commissionSourceSnapshot = isset($row['commission_source']) ? (string) $row['commission_source'] : null;
    $o->created_at             = $row['created_at'] ?? null;
    $o->updated_at             = $row['updated_at'] ?? null;
    return $o;
}

}
