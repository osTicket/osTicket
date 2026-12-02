<?php

require 'client.inc.php';
require_once INCLUDE_DIR.'class.emailchange.php';

header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

$errors = array();
$done = false;
$requested = false;
$confirming = isset($_GET['user'], $_GET['token'])
    || isset($_POST['user'], $_POST['token']);
$userId = isset($_POST['user']) ? $_POST['user']
    : (isset($_GET['user']) ? $_GET['user'] : null);
$token = isset($_POST['token']) ? $_POST['token']
    : (isset($_GET['token']) ? $_GET['token'] : null);

if ($_POST) {
    if (isset($_POST['do']) && $_POST['do'] === 'confirm' && $confirming)
        $done = ClientEmailChange::confirm($userId, $token, $errors);
    elseif (isset($_POST['do']) && $_POST['do'] === 'request'
            && $thisclient && !$thisclient->isGuest())
        $requested = ClientEmailChange::request($thisclient,
            $_POST['email'], $_POST['password'], $errors);
    else
        $errors['err'] = __('Access denied');
}

require CLIENTINC_DIR.'header.inc.php';
?>
<h1><?php echo __('Change Email Address'); ?></h1>
<?php if ($done) { ?>
<p><?php echo __('Your email address has been changed.'); ?></p>
<?php } elseif ($requested) { ?>
<p><?php echo __('Check the new address for a confirmation link. Your current address remains active until you confirm it.'); ?></p>
<?php } elseif ($confirming) { ?>
<p><?php echo Format::htmlchars($errors['err']); ?></p>
<form action="email-change.php" method="post">
    <?php csrf_token(); ?>
    <input type="hidden" name="do" value="confirm" />
    <input type="hidden" name="user" value="<?php echo Format::htmlchars($userId, true); ?>" />
    <input type="hidden" name="token" value="<?php echo Format::htmlchars($token, true); ?>" />
    <input type="submit" value="<?php echo __('Confirm Email Address'); ?>" />
</form>
<?php } elseif ($thisclient && !$thisclient->isGuest()
        && ($acct = $thisclient->getAccount())
        && ClientEmailChange::canRequest($acct->getUser())) { ?>
<?php if ($pending = ClientEmailChange::pending($acct->getUser())) { ?>
<p><?php echo __('Pending email change to'); ?>
    <strong><?php echo Format::htmlchars($pending['address']); ?></strong>.
    <?php echo __('Check that inbox for the confirmation link. A new request will replace this one.'); ?>
</p>
<?php } ?>
<p><?php echo __('Your current email remains active until the new address is confirmed.'); ?></p>
<form action="email-change.php" method="post">
    <?php csrf_token(); ?>
    <input type="hidden" name="do" value="request" />
    <p><?php echo __('New Email Address'); ?>:
        <input type="email" name="email" value="<?php echo Format::htmlchars($_POST['email'], true); ?>" />
        <?php echo Format::htmlchars($errors['email']); ?></p>
    <p><?php echo __('Current Password'); ?>:
        <input type="password" name="password" />
        <?php echo Format::htmlchars($errors['password']); ?></p>
    <p><?php echo Format::htmlchars($errors['err']); ?></p>
    <input type="submit" value="<?php echo __('Send Confirmation'); ?>" />
</form>
<?php } else { ?>
<p><?php echo __('Sign in to request an email change.'); ?></p>
<?php } ?>
<?php require CLIENTINC_DIR.'footer.inc.php'; ?>
