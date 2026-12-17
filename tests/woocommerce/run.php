<?php
// SPDX-License-Identifier: AGPL-3.0-only

$failed = 0;
foreach (['orders', 'single_import', 'sync', 'products', 'refunds', 'refund_retry', 'refund_status', 'visibility', 'assignment', 'stock_correction', 'download_settings', 'delivery_time', 'catalog', 'category_store', 'category_export', 'product_filter', 'article_data', 'article_tab', 'templates', 'admin', 'admin_controller', 'bulk_pull', 'integration', 'state', 'product_integration', 'stock_sync', 'export_regressions', 'wordpress'] as $suite) {
    $command = [PHP_BINARY, __DIR__ . '/' . $suite . '.php'];
    $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start test suite ' . $suite);
    }
    $failed += proc_close($process) === 0 ? 0 : 1;
}
echo 'Suites failed: ' . $failed . PHP_EOL;
exit($failed ? 1 : 0);
