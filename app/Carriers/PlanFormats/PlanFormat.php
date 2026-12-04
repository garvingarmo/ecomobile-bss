<?php

namespace App\Carriers\PlanFormats;

/**
 * A carrier's own plan settings (owner, Dec 4 2026: each carrier has its own format). A format lists the carrier's
 * fields in the carrier's own words, and translates its values into the BSS's standard carrier-plan columns
 * (data_mb, talk_minutes, validity_days, …), which everything else uses. Values are kept as the carrier gives them
 * in carrier_plans.raw = ['format' => id(), 'values' => [...]].
 *
 * Field definition: key => ['section', 'label', type, options, required, help]
 *   type: text | textarea | int | money | bool | choice | switch | throttles | billing_code (the carrier's live codes)
 */
interface PlanFormat
{
    /** Format id with a version, stored with the values (e.g. pwg-1). */
    public function id(): string;

    /** @return array<string, array{0: string, 1: string, 2: string, 3: array<string, string>, 4: bool, 5?: string}> */
    public function fields(): array;

    /** True when the carrier's wholesale cost is per line (billing code), not per plan. */
    public function costPerLine(): bool;

    /** The carrier's key holding the plan code, and the one holding its name. */
    public function codeField(): string;

    public function nameField(): string;

    /**
     * Carrier values → standard carrier_plans columns.
     *
     * @param  array<string, mixed>  $v
     * @return array<string, mixed>
     */
    public function standard(array $v): array;

    /**
     * One line per standard value, saying where it came from (shown to staff).
     *
     * @return array<string, string>
     */
    public function explain(): array;
}
