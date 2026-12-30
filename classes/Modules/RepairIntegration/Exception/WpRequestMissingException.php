<?php
declare(strict_types=1);

namespace Xentral\Modules\RepairIntegration\Exception;

/** WordPress hat eindeutig gemeldet, dass es den Vorgang nicht (mehr) gibt. */
final class WpRequestMissingException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('WP_REQUEST_MISSING');
    }

    /** Nur 404 mit eigenem Code zaehlt; Proxy-, Routing- und Wartungsseiten nicht. */
    public static function matches(int $httpCode, string $body): bool
    {
        $answer = $httpCode === 404 ? json_decode($body, true) : null;
        return is_array($answer) && ($answer['code'] ?? null) === 'erp_request_missing';
    }
}
