<?php

/**
 * Store login strikes in the existing config table. This is deliberately
 * separate from ConfigItem: counters must be shared across web workers and
 * updated atomically, while ordinary configuration is loaded by namespace.
 * Failures are counted over the configured timeout. Bucket boundaries can
 * retain a failure for up to ten seconds beyond that window.
 */
class ConfigLoginThrottleStore {
    const BUCKET_SECONDS = 10;
    const MAX_WINDOW_SECONDS = 3600;

    static function clientIp() {
        // Only configured trusted proxies may supply the forwarded address.
        $ip = osTicket::get_client_ip();
        if (!filter_var($ip, FILTER_VALIDATE_IP))
            $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        return (string) $ip;
    }

    static function namespaceFor($realm, $scope) {
        return 'security.login.'.$realm.'.'.$scope;
    }

    static function subject($scope, $username, $ip) {
        return $scope === 'account'
            ? strtolower(trim((string) $username))."\0".$ip
            : $ip;
    }

    static function key($bucket, $subject) {
        // The time prefix makes expired rows removable through the existing
        // (namespace, key) index. The remaining 50 hex digits hide the subject.
        return gmdate('YmdHis', $bucket * self::BUCKET_SECONDS)
            .substr(hash_hmac('sha256', $subject, SECRET_SALT), 0, 50);
    }

    static function keys($now, $timeout, $subject) {
        $timeout = min(self::MAX_WINDOW_SECONDS, max(1, (int) $timeout));
        $first = (int) floor(($now - $timeout) / self::BUCKET_SECONDS);
        $last = (int) floor($now / self::BUCKET_SECONDS);
        $keys = array();
        for ($bucket = $first; $bucket <= $last; ++$bucket)
            $keys[] = self::key($bucket, $subject);
        return $keys;
    }

    /** Return account and source counts, or false when the database fails. */
    static function counts($realm, $username, $timeout, $increment=false) {
        $now = time();
        $ip = self::clientIp();
        $counts = array();
        foreach (array('account', 'source') as $scope) {
            $namespace = self::namespaceFor($realm, $scope);
            $subject = self::subject($scope, $username, $ip);
            if ($increment) {
                $key = self::key((int) floor($now / self::BUCKET_SECONDS),
                    $subject);
                $sql = 'INSERT INTO '.CONFIG_TABLE
                    .' (`namespace`, `key`, `value`) VALUES ('
                    .db_input($namespace).', '.db_input($key).', \'1\')'
                    .' ON DUPLICATE KEY UPDATE `value` = '
                    .'LEAST(CAST(`value` AS UNSIGNED) + 1, 2147483647), '
                    .'`updated` = NOW()';
                if (!db_query($sql, false))
                    return false;
            }
            $keys = array_map('db_input', self::keys($now, $timeout,
                $subject));
            $sql = 'SELECT COALESCE(SUM(CAST(`value` AS UNSIGNED)), 0)'
                .' FROM '.CONFIG_TABLE.' WHERE `namespace` = '
                .db_input($namespace).' AND `key` IN ('
                .implode(', ', $keys).')';
            if (!($result = db_query($sql, false)))
                return false;
            $counts[$scope] = (int) db_result($result);
        }

        if ($increment && random_int(1, 1000) === 1)
            self::clean($realm, $timeout, $now);
        return $counts;
    }

    static function clearAccount($realm, $username, $timeout) {
        $keys = array_map('db_input', self::keys(time(), $timeout,
            self::subject('account', $username, self::clientIp())));
        return db_query('DELETE FROM '.CONFIG_TABLE.' WHERE `namespace` = '
            .db_input(self::namespaceFor($realm, 'account'))
            .' AND `key` IN ('.implode(', ', $keys).')', false);
    }

    static function clean($realm, $timeout, $now) {
        $timeout = min(self::MAX_WINDOW_SECONDS, max(1, (int) $timeout));
        $first = (int) floor(($now - $timeout) / self::BUCKET_SECONDS);
        $cutoff = gmdate('YmdHis', $first * self::BUCKET_SECONDS);
        foreach (array('account', 'source') as $scope)
            db_query('DELETE FROM '.CONFIG_TABLE.' WHERE `namespace` = '
                .db_input(self::namespaceFor($realm, $scope))
                .' AND `key` < '.db_input($cutoff).' LIMIT 1000', false);
    }
}
