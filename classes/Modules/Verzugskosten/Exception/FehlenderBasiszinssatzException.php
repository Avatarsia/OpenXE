<?php
declare(strict_types=1);

namespace Xentral\Modules\Verzugskosten\Exception;

final class FehlenderBasiszinssatzException extends \RuntimeException
{
    public function __construct(private string $fehlendAb, ?\Throwable $previous = null)
    {
        parent::__construct('Basiszinssatz fehlt ab ' . $fehlendAb, 0, $previous);
    }

    public function getFehlendAb(): string
    {
        return $this->fehlendAb;
    }
}
