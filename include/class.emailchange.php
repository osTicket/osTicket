<?php

require_once INCLUDE_DIR.'class.client.php';
require_once INCLUDE_DIR.'class.config.php';

class ClientEmailChange {
    const WINDOW = 3600;
    const NAMESPACE_NAME = 'client-email-change';

    static function canRequest($user) {
        if (!$user || !($account = $user->getAccount())
                || !$account->isActive() || !$account->hasPassword()
                || ($account->get('backend')
                    && $account->get('backend') != 'client'))
            return false;
        foreach ($user->getForms() as $entry) {
            if ($entry->getDynamicForm()->get('type') == 'U'
                    && ($email = $entry->getField('email')))
                return $email->isEditableToUsers();
        }
        return false;
    }

    private static function key($userId) {
        return 'user:'.(int) $userId;
    }

    private static function record($userId) {
        return ConfigItem::lookup(array(
            'namespace' => self::NAMESPACE_NAME,
            'key' => self::key($userId),
        ));
    }

    static function pending($user) {
        if (!$user || !($record = self::record($user->getId()))
                || !($data = json_decode($record->value, true))
                || !is_array($data)
                || !isset($data['old'], $data['new'], $data['expires'])
                || !is_string($data['old'])
                || !is_string($data['new'])
                || !Validator::is_email($data['new'])
                || !is_numeric($data['expires'])
                || $data['expires'] < time()
                || strcasecmp($data['old'],
                    $user->getDefaultEmailAddress()))
            return null;

        return array('address' => $data['new'],
            'expires' => (int) $data['expires']);
    }

    static function request($client, $address, $password, &$errors) {
        global $cfg;

        if (!$client || $client->isGuest()
                || !($account = $client->getAccount())
                || !$account->isActive()
                || !$account->hasPassword()
                || ($account->get('backend')
                    && $account->get('backend') != 'client')) {
            $errors['err'] = __('Email changes are unavailable for this account.');
            return false;
        }

        $user = $account->getUser();
        if (!self::canRequest($user)) {
            $errors['err'] = __('Email changes are unavailable for this account.');
            return false;
        }
        $address = is_string($address) ? trim($address) : '';
        if (!Validator::is_email($address)
                || !strcasecmp($address, $user->getDefaultEmailAddress())
                || UserEmail::lookup(array('address' => $address))) {
            $errors['email'] = __('Enter a different, unused email address.');
            return false;
        }
        if (!is_string($password)
                || !$account->hasCurrentPassword($password)) {
            $errors['password'] = __('Current password is required.');
            return false;
        }
        if (!($sender = $cfg->getDefaultEmail())) {
            $errors['err'] = __('Unable to send a confirmation email.');
            return false;
        }

        $token = Misc::randCode(48);
        $payload = json_encode(array(
            'old' => $user->getDefaultEmailAddress(),
            'new' => $address,
            'token_hash' => hash('sha256', $token),
            'expires' => time() + self::WINDOW,
        ));
        if (!$payload) {
            $errors['err'] = __('Unable to prepare an email change.');
            return false;
        }
        $record = self::record($user->getId());
        if (!$record) {
            $record = new ConfigItem(array(
                'namespace' => self::NAMESPACE_NAME,
                'key' => self::key($user->getId()),
            ));
        }
        $record->value = $payload;
        if (!$record->save()) {
            $errors['err'] = __('Unable to prepare an email change.');
            return false;
        }

        $link = sprintf('%s/email-change.php?%s', $cfg->getBaseUrl(),
            Http::build_query(array('user' => $user->getId(),
                'token' => $token), false, '&'));
        $subject = __('Confirm your new email address');
        $body = sprintf(__('Confirm this address for your help desk account: %s'),
            $link);
        if (!$sender->send($address, $subject, $body, null,
                array('text' => true))) {
            ConfigItem::objects()->filter(array(
                'id' => $record->id,
                'value' => $payload,
            ))->delete();
            $errors['err'] = __('Unable to send a confirmation email.');
            return false;
        }

        $sender->send($user->getDefaultEmailAddress(),
            __('Email change requested'),
            __('An email change was requested for your help desk account. Your current address remains active until the new address is confirmed.'),
            null, array('text' => true));
        return true;
    }

    static function confirm($userId, $token, &$errors) {
        global $cfg;

        if (!is_numeric($userId) || (int) $userId < 1
                || !is_string($token) || strlen($token) > 128
                || !($record = self::record($userId))
                || !($pending = json_decode($record->value, true))
                || !is_array($pending)
                || !isset($pending['old'], $pending['new'],
                    $pending['token_hash'], $pending['expires'])
                || !is_string($pending['old'])
                || !is_string($pending['new'])
                || !is_string($pending['token_hash'])
                || !hash_equals($pending['token_hash'], hash('sha256', $token))
                || !is_numeric($pending['expires'])
                || $pending['expires'] < time()) {
            $errors['err'] = __('This email confirmation link is invalid or expired.');
            return false;
        }

        $user = User::lookup((int) $userId);
        if (!$user || !($account = $user->getAccount())
                || !$account->isActive()
                || !$account->hasPassword()
                || ($account->get('backend')
                    && $account->get('backend') != 'client')
                || !self::canRequest($user)
                || strcasecmp($user->getDefaultEmailAddress(),
                    $pending['old'])
                || !Validator::is_email($pending['new'])
                || UserEmail::lookup(array('address' => $pending['new']))) {
            $errors['err'] = __('This email change can no longer be completed.');
            return false;
        }

        // A second use of the same link must not complete the change again.
        if (ConfigItem::objects()->filter(array(
                'id' => $record->id,
                'value' => $record->value,
            ))->delete() != 1) {
            $errors['err'] = __('This email confirmation link has been used.');
            return false;
        }

        $old = $user->getDefaultEmailAddress();
        $user->default_email->address = $pending['new'];
        if (!$user->default_email->save()) {
            $errors['err'] = __('Unable to update the email address.');
            return false;
        }
        $account->cancelResetTokens();

        if ($sender = $cfg->getDefaultEmail())
            $sender->send($old, __('Email address changed'),
                __('The email address for your help desk account was changed.'),
                null, array('text' => true));
        return true;
    }
}
