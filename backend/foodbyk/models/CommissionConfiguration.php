<?php

class CommissionConfiguration extends Model {

    protected static string $table = 'commission_configurations';

    public function __construct(
        public int $revision = 1,
        public string $status = 'draft',
        public string $pricing_mode = BasketPricingService::MODE_BASKET_COST_RECOVERY,
        public int $commission_rate_bps = 330,
        public int $reference_base_subtotal_cents = 9700,
        public int $payfast_percent_bps = 320,
        public int $payfast_fixed_fee_cents = 200,
        public int $whatsapp_per_order_cents = 102,
        public int $email_cost_cents = 0,
        public string $source_label = 'launch_assumption',
        public string $source_notes = '',
        public ?int $updated_by = null,
        public ?string $updated_at = null
    ) {}

    public static function current(bool $lockForUpdate = false): ?static {
        $sql = 'SELECT * FROM commission_configurations WHERE id = 1';
        if ($lockForUpdate) $sql .= ' FOR UPDATE';
        $stmt = Database::getConnection()->query($sql);
        $row = $stmt->fetch();
        return $row ? static::fromRow($row) : null;
    }

    protected function toArray(): array {
        return [
            'revision' => $this->revision,
            'status' => $this->status,
            'pricing_mode' => $this->pricing_mode,
            'commission_rate_bps' => $this->commission_rate_bps,
            'reference_base_subtotal' => CommissionService::formatCents($this->reference_base_subtotal_cents),
            'payfast_percent_bps' => $this->payfast_percent_bps,
            'payfast_fixed_fee' => CommissionService::formatCents($this->payfast_fixed_fee_cents),
            'whatsapp_per_order' => CommissionService::formatCents($this->whatsapp_per_order_cents),
            'email_cost' => CommissionService::formatCents($this->email_cost_cents),
            'source_label' => $this->source_label,
            'source_notes' => $this->source_notes,
            'updated_by' => $this->updated_by,
        ];
    }

    protected static function fromRow(array $row): static {
        $configuration = new static(
            revision: (int) $row['revision'],
            status: (string) $row['status'],
            pricing_mode: (string) ($row['pricing_mode'] ?? BasketPricingService::MODE_BASKET_COST_RECOVERY),
            commission_rate_bps: (int) $row['commission_rate_bps'],
            reference_base_subtotal_cents: CommissionService::moneyToCents($row['reference_base_subtotal']) ?? 0,
            payfast_percent_bps: (int) $row['payfast_percent_bps'],
            payfast_fixed_fee_cents: CommissionService::moneyToCents($row['payfast_fixed_fee']) ?? 0,
            whatsapp_per_order_cents: CommissionService::moneyToCents($row['whatsapp_per_order']) ?? 0,
            email_cost_cents: CommissionService::moneyToCents($row['email_cost']) ?? 0,
            source_label: (string) $row['source_label'],
            source_notes: (string) ($row['source_notes'] ?? ''),
            updated_by: isset($row['updated_by']) ? (int) $row['updated_by'] : null,
            updated_at: $row['updated_at'] ?? null
        );
        $configuration->id = (int) $row['id'];
        return $configuration;
    }
}
