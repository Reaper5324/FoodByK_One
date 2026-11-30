<?php

class OrderItem extends Model {

protected static string $table = 'order_items';
private ?int $baseUnitPriceCentsSnapshot = null;
private ?int $commissionUnitAmountCentsSnapshot = null;
private ?int $commissionRateBpsSnapshot = null;
private ?int $pricingBaseLineCentsSnapshot = null;
private ?int $pricingDiscountCentsSnapshot = null;
private ?int $pricingDiscountedLineCentsSnapshot = null;
private ?int $pricingRecoveryUnitCentsSnapshot = null;
private ?int $pricingRecoveryLineCentsSnapshot = null;
private ?int $pricingFinalLineCentsSnapshot = null;
public ?string $image_url = null;
public array $customizations = [];

public function __construct(
    public string $product_name = '',
    public int   $order_id   = 0,
    public int   $product_id = 0,
    public int   $quantity   = 1,
    public int   $free_quantity = 0,
    public float $unit_price = 0.0,
    public ?string $customization_json = null
) {}

public function save(): bool {
    if ($this->quantity < 1 || $this->free_quantity < 0 || $this->free_quantity > $this->quantity) return false;
    return parent::save();
}

public function getLineTotal(): float {
    return round($this->unit_price * $this->quantity, 2);
}

public function setCommissionSnapshot(int $baseUnitPriceCents, int $commissionUnitAmountCents, int $rateBps): void {
    $this->baseUnitPriceCentsSnapshot = $baseUnitPriceCents;
    $this->commissionUnitAmountCentsSnapshot = $commissionUnitAmountCents;
    $this->commissionRateBpsSnapshot = $rateBps;
}

public function setBasketPricingSnapshot(
    int $baseLineCents,
    int $discountCents,
    int $discountedLineCents,
    int $recoveryUnitCents,
    int $recoveryLineCents,
    int $finalLineCents
): void {
    $this->pricingBaseLineCentsSnapshot = $baseLineCents;
    $this->pricingDiscountCentsSnapshot = $discountCents;
    $this->pricingDiscountedLineCentsSnapshot = $discountedLineCents;
    $this->pricingRecoveryUnitCentsSnapshot = $recoveryUnitCents;
    $this->pricingRecoveryLineCentsSnapshot = $recoveryLineCents;
    $this->pricingFinalLineCentsSnapshot = $finalLineCents;
}

public function getProduct(): ?Product {
    return Product::findById($this->product_id);
}

    protected function toArray(): array {
        return [
            'order_id'     => $this->order_id,
            'product_id'   => $this->product_id,
            'product_name' => $this->product_name,
            'quantity'     => $this->quantity,
            'free_quantity' => $this->free_quantity,
            'unit_price'   => $this->unit_price,
            'base_unit_price' => $this->baseUnitPriceCentsSnapshot === null
                ? null
                : CommissionService::formatCents($this->baseUnitPriceCentsSnapshot),
            'commission_unit_amount' => $this->commissionUnitAmountCentsSnapshot === null
                ? null
                : CommissionService::formatCents($this->commissionUnitAmountCentsSnapshot),
            'commission_rate_bps' => $this->commissionRateBpsSnapshot,
            'pricing_base_line_total' => $this->pricingBaseLineCentsSnapshot === null ? null : CommissionService::formatCents($this->pricingBaseLineCentsSnapshot),
            'pricing_discount_amount' => $this->pricingDiscountCentsSnapshot === null ? null : CommissionService::formatCents($this->pricingDiscountCentsSnapshot),
            'pricing_discounted_line_total' => $this->pricingDiscountedLineCentsSnapshot === null ? null : CommissionService::formatCents($this->pricingDiscountedLineCentsSnapshot),
            'pricing_recovery_unit_amount' => $this->pricingRecoveryUnitCentsSnapshot === null ? null : CommissionService::formatCents($this->pricingRecoveryUnitCentsSnapshot),
            'pricing_recovery_line_amount' => $this->pricingRecoveryLineCentsSnapshot === null ? null : CommissionService::formatCents($this->pricingRecoveryLineCentsSnapshot),
            'pricing_final_line_total' => $this->pricingFinalLineCentsSnapshot === null ? null : CommissionService::formatCents($this->pricingFinalLineCentsSnapshot),
            'customization_json' => $this->customization_json ?? json_encode($this->customizations, JSON_UNESCAPED_UNICODE),
        ];
    }

    protected static function fromRow(array $row): static {
        $i               = new static();
        $i->id           = (int)   $row['id'];
        $i->order_id     = (int)   $row['order_id'];
        $i->product_id   = (int)   $row['product_id'];
        $i->product_name = (string) ($row['product_name'] ?? '');
        $i->quantity     = (int)   $row['quantity'];
        $i->free_quantity = (int) ($row['free_quantity'] ?? 0);
        $i->unit_price   = (float) $row['unit_price'];
        $i->baseUnitPriceCentsSnapshot = isset($row['base_unit_price'])
            ? CommissionService::moneyToCents($row['base_unit_price'])
            : null;
        $i->commissionUnitAmountCentsSnapshot = isset($row['commission_unit_amount'])
            ? CommissionService::moneyToCents($row['commission_unit_amount'])
            : null;
        $i->commissionRateBpsSnapshot = isset($row['commission_rate_bps'])
            ? (int) $row['commission_rate_bps']
            : null;
        $i->pricingBaseLineCentsSnapshot = isset($row['pricing_base_line_total'])
            ? CommissionService::moneyToCents($row['pricing_base_line_total'])
            : null;
        $i->pricingDiscountCentsSnapshot = isset($row['pricing_discount_amount'])
            ? CommissionService::moneyToCents($row['pricing_discount_amount'])
            : null;
        $i->pricingDiscountedLineCentsSnapshot = isset($row['pricing_discounted_line_total'])
            ? CommissionService::moneyToCents($row['pricing_discounted_line_total'])
            : null;
        $i->pricingRecoveryUnitCentsSnapshot = isset($row['pricing_recovery_unit_amount'])
            ? CommissionService::moneyToCents($row['pricing_recovery_unit_amount'])
            : null;
        $i->pricingRecoveryLineCentsSnapshot = isset($row['pricing_recovery_line_amount'])
            ? CommissionService::moneyToCents($row['pricing_recovery_line_amount'])
            : null;
        $i->pricingFinalLineCentsSnapshot = isset($row['pricing_final_line_total'])
            ? CommissionService::moneyToCents($row['pricing_final_line_total'])
            : null;
        $i->customization_json = (string) ($row['customization_json'] ?? '[]');
        $decoded = json_decode($i->customization_json, true);
        $i->customizations = is_array($decoded) ? $decoded : [];
        return $i;
    }
}

