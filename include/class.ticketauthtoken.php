<?php

require_once INCLUDE_DIR.'class.base32.php';

class TicketAccessToken {
    const LIFETIME = 604800; // Seven days

    static function issue($ticket, $user, $issuedAt=null) {
        if ($issuedAt === null)
            $issuedAt = time();
        if (!is_int($issuedAt) || $issuedAt < 1
                || $issuedAt > 0xffffffff)
            return null;

        $role = $user->getId() == $ticket->getOwnerId() ? 'o' : 'c';
        $prefix = sprintf('%s2x%s%08x', $role,
            Base32::encode(pack('VV', $user->getId(), $ticket->getId())),
            $issuedAt);
        return $prefix.hash_hmac('sha256',
            $prefix.'|'.$ticket->getCreateDate(), SECRET_SALT);
    }

    static function inspect($token) {
        if (!is_string($token)
                || !preg_match('/^(?<role>[oc])2x(?<ids>[a-z0-5]{13})(?<issued>[0-9a-f]{8})[0-9a-f]{64}$/',
                    $token, $match))
            return null;

        $ids = Base32::decode($match['ids']);
        if (!is_string($ids) || strlen($ids) != 8)
            return null;
        $ids = unpack('Vuser/Vticket', $ids);
        $issuedAt = hexdec($match['issued']);
        if (!$ids['user'] || !$ids['ticket'] || !$issuedAt
                || $issuedAt > time()
                || time() - $issuedAt > self::LIFETIME)
            return null;

        return array(
            'role' => $match['role'],
            'user' => $ids['user'],
            'ticket' => $ids['ticket'],
            'issued' => $issuedAt,
        );
    }

    static function verify($ticket, $user, $token, $issuedAt) {
        $expected = self::issue($ticket, $user, $issuedAt);
        return $expected && hash_equals($expected, $token);
    }
}
