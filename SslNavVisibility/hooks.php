<?php

use Modules\Addons\SslNavVisibility\Support\SslNav;

/**
 * Hide the SSL nav entry while SSL is not sellable.
 *
 * ClientAreaHeadOutput is echoed raw into the page head, so returning a
 * scoped stylesheet is enough - no core view or route is touched. Returning
 * null leaves the page exactly as PNLCS rendered it.
 */
add_hook('ClientAreaHeadOutput', 10, function (array $params): ?string {
    $html = SslNav::headHtml();

    return $html !== '' ? $html : null;
});
