<?php

// Standalone: php tests/dhl_tracking_offline.php. No bootstrap, network or real database.
namespace Xentral\Components\Logger {
    class Logger
    {
        public function warning($message) { $GLOBALS['warnings'][] = $message; }
    }
}

namespace Xentral\Components\Database {
    final class Database
    {
        public array $rows = [];
        public array $states = [];
        public array $issues = [];
        public bool $installed = false;
        public bool $busy = false;

        public function fetchValue($sql, $params = [])
        {
            return match (true) {
                str_contains($sql, 'GET_LOCK') => (string)(int)!$this->busy,
                str_contains($sql, 'RELEASE_LOCK') => 1,
                str_contains($sql, 'konfiguration') => $this->states[$params['name']] ?? false,
                str_contains($sql, 'information_schema.tables') => $this->installed,
                str_contains($sql, 'versandpakete') => in_array($this->rows[$params['id']], ['neu', 'versendet'], true),
            };
        }

        public function perform($sql, $params = [])
        {
            if (str_starts_with($sql, 'CREATE TABLE IF NOT EXISTS dhl_tracking_issue')) {
                $this->installed = true;
                return;
            }
            if (str_contains($sql, 'dhl_tracking_issue')) {
                if (!$this->installed) {
                    throw new \RuntimeException('missing tracking table');
                }
                if (str_starts_with($sql, 'DELETE')) {
                    unset($this->issues[$params['id']]);
                } else {
                    $this->issues[$params['id']] = $params;
                }
                return;
            }
            if (str_contains($sql, 'konfiguration')) {
                $this->states[$params['name']] = $params['value'];
                return;
            }
            $this->rows[$params['id']] = str_contains($sql, "SET status = 'abgeschlossen'") ? 'abgeschlossen' : 'versendet';
        }
    }
}

namespace Xentral\Carrier\DhlRest {
    use Xentral\Components\Database\Database;

    require __DIR__ . '/../classes/Modules/ShippingMethod/Model/ShipmentStatus.php';
    require __DIR__ . '/../classes/Carrier/DhlRest/DhlTrackingApi.php';
    require __DIR__ . '/../classes/Carrier/DhlRest/DhlTrackingIssues.php';
    require __DIR__ . '/../classes/Carrier/DhlRest/DhlTrackingRun.php';
    require __DIR__ . '/../classes/Carrier/DhlRest/AdditionalInsurance.php';
    require __DIR__ . '/../www/lib/versandarten/dhl_rest.php';

    function time() { return (int)$GLOBALS['clock']; }
    function microtime($asFloat) { return $GLOBALS['clock']; }
    function usleep($us) { $GLOBALS['clock'] += $us / 1000000; }
    function curl_init($url) { return $url; }
    function curl_setopt_array($ch, $opts) {}
    function curl_getinfo($ch, $option) { return $GLOBALS['http']; }
    function curl_exec($url) {
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $id = $query['trackingNumber'];
        $GLOBALS['calls'][] = [time(), $id];
        return $GLOBALS['body'] ?? json_encode(['shipments' => [['id' => $id, 'status' => ['statusCode' => $GLOBALS['code']]]]]);
    }
    function check($condition, $message) {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
        echo "PASS $message\n";
    }

    $module = (new \ReflectionClass(\Versandart_dhl_rest::class))->newInstanceWithoutConstructor();
    $settings = new \ReflectionProperty($module, 'settings');
    $settings->setValue($module, (object)['tracking_api_key' => bin2hex(random_bytes(16))]);
    $key = $module->trackingClient()->quotaId();
    $form = ['tracking_api_key' => '********'];
    check(!$module->ValidateSettings($form) && hash('sha256', $form['tracking_api_key']) === $key, 'masked save');
    $other = (new \ReflectionClass($module))->newInstanceWithoutConstructor();
    $settings->setValue($other, (object)['tracking_api_key' => bin2hex(random_bytes(16))]);
    check($other->trackingClient()->quotaId() !== $key, 'separate keys');
    $settings->setValue($other, (object)['sandbox' => 1]);
    check($other->trackingClient() === null, 'sandbox');
    $clock = strtotime('2026-07-01 10:00 UTC');
    check(DhlTrackingRun::slot($clock - 1) === null && DhlTrackingRun::slot($clock) === '2026070112'
        && DhlTrackingRun::slot($clock + 7200) === null, 'summer window');
    check(DhlTrackingRun::slot(strtotime('2026-12-01 17:00 UTC')) === '2026120118', 'winter window');
    $db = new Database();
    check((new DhlTrackingIssues($db))->hintSql() === 'NULL', 'list before first tracking run');
    $run = new DhlTrackingRun($db);
    $calls = $packets = [];
    foreach (range(300, 1) as $id) {
        $db->rows[$id] = 'versendet';
        $packets[$id] = [$module, ['tracking' => (string)$id]];
    }
    $db->busy = true;
    $run->run($key, $packets);
    check(!$calls, 'parallel lock');
    $db->busy = false;
    $http = 200;
    $code = 'pre-transit';
    $run->run($key, $packets);
    check($db->rows[1] === 'versendet' && count($calls) === 5, 'no regression and bounded batch');
    $http = 404;
    for ($i = 0; $i < 40; ++$i) {
        $clock += 60;
        $run->run($key, $packets);
    }
    check(count($calls) === 125 && $calls[124][1] === '125', '125 including errors, no restart');
    check($db->issues[6]['issue'] === 'pending' && $db->rows[6] === 'versendet', '404 is not a delivery failure');
    check(min(array_map(static fn($i) => $calls[$i][0] - $calls[$i-1][0], range(1, 124))) >= 5, 'request spacing');
    $clock = strtotime('2026-07-01 16:00 UTC');
    $db->rows[126] = 'abgeschlossen';
    $http = 200;
    $code = 'delivered';
    $run->run($key, $packets);
    check($calls[125][1] === '127' && $db->rows[127] === 'abgeschlossen', 'rotation, stale completed packet, delivery');
    $clock += 60;
    $http = 429;
    (new \ReflectionProperty($module, 'logger'))->setValue($module, new \Xentral\Components\Logger\Logger());
    $before = count($calls);
    $run->run($key, $packets);
    check($module->trackingClient()->isSuspended() && $warnings === ['DHL shipment tracking: HTTP 429'], '429 sanitized');
    check($db->issues[end($calls)[1]]['issue'] === 'limit', 'quota problem distinct from delivery');
    $fresh = (new \ReflectionClass($module))->newInstanceWithoutConstructor();
    $settings->setValue($fresh, $settings->getValue($module));
    foreach ($packets as $id => $packet) {
        $packets[$id][0] = $fresh;
    }
    $http = 200;
    $clock += 60;
    (new DhlTrackingRun($db))->run($fresh->trackingClient()->quotaId(), $packets);
    check(count($calls) === $before + 1, '429 persists for a fresh client');
    $clock = strtotime('2026-07-02 10:00 UTC');
    $run->run($key, $packets);
    check(count($calls) > $before + 1, 'resume next slot');

    $db = new Database();
    $run = new DhlTrackingRun($db);
    $db->rows[1] = 'neu';
    $packets = [1 => [$fresh, ['tracking' => 'ABC']]];
    $code = 'failure';
    $run->run($key, $packets);
    check($db->rows[1] === 'neu' && $db->issues[1] === ['id' => 1, 'hash' => hash('sha256', 'ABC'), 'issue' => 'failure'],
        'delivery problem stored without raw response or status change');
    $clock += 6 * 3600;
    $code = 'transit';
    $run->run($key, $packets);
    check($db->rows[1] === 'versendet' && !$db->issues, 'recovery clears previous problem');
    $api = $fresh->trackingClient();
    $body = '{"shipments":[{"id":"ABC","returnFlag":true,"status":{"statusCode":"delivered"}}]}';
    check($api->getStatus('ABC') === null && $api->lastIssue() === 'return', 'return is not a delivery');
    $body = '{"shipments":[{"id":"ABC"},{"id":"ABC"}]}';
    check($api->getStatus('ABC') === null && $api->lastIssue() === 'ambiguous', 'ambiguous tracking');
    $body = '{"shipments":[{"id":"ABC","status":{"statusCode":"other"}}]}';
    check($api->getStatus('ABC') === null && $api->lastIssue() === 'unknown', 'unknown status is not a failure');
    $body = 'invalid';
    (new \ReflectionProperty($fresh, 'logger'))->setValue($fresh, new \Xentral\Components\Logger\Logger());
    check($fresh->GetShipmentStatus('ABC') === null && $api->lastIssue() === 'request', 'malformed response is a technical error');
}
