<?php

// SPDX-License-Identifier: LicenseRef-EGPL-3.1

// A frequent continuation must not increase the polling rate of other carriers.
$dhlTrackingOnly = true;
require __DIR__ . '/shipment_tracking.php';
