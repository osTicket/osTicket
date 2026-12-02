<?php

/**
 * Bound anonymous uploads before they become temporary attachment files.
 * The database counter is shared by PHP workers and by web nodes using the
 * same osTicket database. The session counter limits one browser's uploads
 * during the same hour.
 */
class AnonymousUploadLimiter {
    const SESSION_MAX_FILES = 20;
    const IP_MAX_FILES = 100;
    const WINDOW_SECONDS = 3600;

    static function reserve($size) {
        global $thisstaff, $thisclient, $cfg;

        if ($thisstaff || ($thisclient && !$thisclient->isGuest()))
            return true;

        $size = max(0, (int) $size);
        $window = (int) floor(time() / self::WINDOW_SECONDS);
        $session = $_SESSION[':anonymousUploadQuota'] ?? array();
        if (($session['window'] ?? null) !== $window)
            $session = array('window' => $window, 'files' => 0, 'bytes' => 0);

        // Keep the byte budget useful when the configured per-file limit is
        // higher than the default, while retaining an absolute storage bound.
        $maxFileSize = max(0, (int) $cfg->getMaxFileSize());
        $sessionMaxBytes = max(50 << 20, min(250 << 20, 20 * $maxFileSize));
        $ipMaxBytes = max(250 << 20, min(1 << 30, 100 * $maxFileSize));
        if ($session['files'] >= self::SESSION_MAX_FILES
                || $size > $sessionMaxBytes - $session['bytes']
                || $size > $ipMaxBytes)
            return false;

        // Only trusted proxy headers may affect this address. Never use a
        // client-supplied X-Forwarded-For header directly as the rate key.
        $ip = osTicket::get_client_ip();
        if (!filter_var($ip, FILTER_VALIDATE_IP))
            $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $key = gmdate('YmdH', $window * self::WINDOW_SECONDS)
            . substr(hash_hmac('sha256', $ip, SECRET_SALT), 0, 54);

        $count = "CAST(SUBSTRING_INDEX(`value`, ':', 1) AS UNSIGNED)";
        $bytes = "CAST(SUBSTRING_INDEX(`value`, ':', -1) AS UNSIGNED)";
        $sql = 'INSERT INTO '.CONFIG_TABLE.' (`namespace`, `key`, `value`)'
            .' VALUES (\'security.upload.rate\', '.db_input($key).', '
            .db_input('1:'.$size).')'
            .' ON DUPLICATE KEY UPDATE `value` = IF('
            .$count.' < '.self::IP_MAX_FILES
            .' AND '.$bytes.' <= '.($ipMaxBytes - $size).', '
            .'CONCAT('.$count.' + 1, \':\', '.$bytes.' + '.$size.'), `value`)';

        // A no-op duplicate update means this IP reached its count or byte
        // budget. A database failure also denies the upload. Reservations
        // count attempts that pass validation, even if file storage fails.
        if (!db_query($sql) || !db_affected_rows())
            return false;

        $session['files']++;
        $session['bytes'] += $size;
        $_SESSION[':anonymousUploadQuota'] = $session;

        // The key starts with the UTC hour, so this uses the config table's
        // existing (namespace, key) index for bounded stale-counter cleanup.
        if (mt_rand(1, 1000) == 1) {
            $expired = gmdate('YmdH', ($window - 48) * self::WINDOW_SECONDS);
            db_query('DELETE FROM '.CONFIG_TABLE
                .' WHERE `namespace` = \'security.upload.rate\''
                .' AND `key` < '.db_input($expired), false);
        }

        return true;
    }
}
