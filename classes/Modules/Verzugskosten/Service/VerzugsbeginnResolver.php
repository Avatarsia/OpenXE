<?php
declare(strict_types=1);

namespace Xentral\Modules\Verzugskosten\Service;

final class VerzugsbeginnResolver
{
    public static function ermittle(?string $versendetAm, string $rechnungsdatum, int $zahlungszieltage, ?string $ersteMahnungVersendet): \DateTimeImmutable
    {
        $rechnung = new \DateTimeImmutable(substr($rechnungsdatum, 0, 10));
        $basis = empty($versendetAm) || str_starts_with($versendetAm, '0000-00-00')
            ? $rechnung : new \DateTimeImmutable(substr($versendetAm, 0, 10));
        $beginn = $basis->modify('+31 days');
        if (!empty($ersteMahnungVersendet) && !str_starts_with($ersteMahnungVersendet, '0000-00-00')) {
            $mahnung = new \DateTimeImmutable(substr($ersteMahnungVersendet, 0, 10));
            $beginn = min($beginn, $mahnung->modify('+1 day'));
        }
        return max($beginn, $rechnung->modify('+' . (max(0, $zahlungszieltage) + 1) . ' days'));
    }
}
