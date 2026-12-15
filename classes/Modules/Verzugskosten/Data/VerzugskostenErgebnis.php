<?php
declare(strict_types=1);

namespace Xentral\Modules\Verzugskosten\Data;

final class VerzugskostenErgebnis
{
    public function __construct(
        public readonly bool $kostenBerechnet,
        public readonly ?string $grund,
        public readonly string $kundentyp,
        public readonly float $offen,
        public readonly float $zinsen,
        public readonly float $pauschale,
        public readonly float $gesamt,
        public readonly array $perioden,
        public readonly ?string $verzugsbeginn
    ) {
    }

    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
