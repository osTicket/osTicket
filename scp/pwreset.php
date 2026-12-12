<?php
/*********************************************************************
    pwreset.php

    Handles step 2, 3 and 5 of password resetting
        1. Fail to login (2+ fail login attempts)
        2. Visit password reset form and enter username or email
        3. Receive an email with a link and follow it
        4. Visit password reset form again, with the link
        5. Enter the username or email address again and login
        6. Password change is now required, user changes password and
           continues on with the session

    Peter Rotich <peter@osticket.com>
    Jared Hancock <jared@osticket.com>
    Copyright (c)  2006-2013 osTicket
    http://www.osticket.com

    Released under the GNU General Public License WITHOUT ANY WARRANTY.
    See LICENSE.TXT for details.

    vim: expandtab sw=4 ts=4 sts=4:
**********************************************************************/
require_once('../main.inc.php');
if(!defined('INCLUDE_DIR')) die('Fatal Error. Kwaheri!');

// Bootstrap gettext translations. Since no one is yet logged in, use the
// system or browser default
TextDomain::configureForUser();

require_once(INCLUDE_DIR.'class.staff.php');
require_once(INCLUDE_DIR.'class.csrf.php');

$tpl = 'pwreset.php';
if (!$cfg->allowPasswordReset() && isset($_POST['do'])
        && $_POST['do'] === 'sendmail') {
    $_SESSION['_staff']['auth']['msg'] = __('Password resets are disabled');
    return header('Location: index.php');
}
if($_POST) {
    if (!$ost->checkCSRFToken()) {
        Http::response(400, __('Valid CSRF Token Required'));
        exit;
    }
    switch ($_POST['do']) {
        case 'sendmail':
            $start = microtime(true);
            $userid = (string) $_POST['userid'];
            if (Validator::is_userid($userid)
                    && ($staff=Staff::lookup($userid))) {
                if (!$staff->hasPassword()
                        || (($bk=$staff->getAuthBackend()) && !($bk instanceof osTicketStaffAuthentication)))
                    $msg = __('Unable to reset password. Contact your administrator');
                else {
                    $staff->sendResetEmail();
                    $tpl = 'pwreset.sent.php';
                }
            }
            else
                $tpl = 'pwreset.sent.php';

            $min = 1.4;
            $jitter = random_int(0, 250) / 1000;
            $target = $min + $jitter;

            $elapsed = microtime(true) - $start;
            if ($elapsed < $target)
                usleep((int)(($target - $elapsed) * 1_000_000));

            break;
        case 'newpasswd':
            // Only scalar form fields may reach the reset authentication backend.
            if (!isset($_POST['userid'], $_POST['token'])
                    || !is_string($_POST['userid'])
                    || !is_string($_POST['token'])) {
                Http::response(400);
                exit;
            }
            // TODO: Compare passwords
            $tpl = 'pwreset.login.php';
            $errors = array();
            if ($staff = StaffAuthenticationBackend::processSignOn($errors)) {
                $info = array('page' => 'index.php');
                Http::redirect($info['page']);
            }
            else
                $msg = __('We could not verify this reset request. Request a new link or contact your administrator.');
            break;
    }
}
elseif ($_GET['token']) {
    $msg = __('Please enter your username or email');
    if (($id = ConfigItem::getValidResetTokenOwner($_GET['token'], $cfg->getPwResetWindow()))
            && is_numeric($id)
            && ($staff = Staff::lookup( (int) $id))
            && ($cfg->allowPasswordReset() || !$staff->hasPassword()))
        // TODO: Detect staff confirmation (for welcome email)
        $tpl = 'pwreset.login.php';
    else
        $msg = __('We could not verify this reset request. Request a new link or contact your administrator.');
}
elseif ($cfg->allowPasswordReset()) {
    $msg = __('Enter your username or email address below');
}
else {
    $_SESSION['_staff']['auth']['msg']=__('Password resets are disabled');
    return header('Location: index.php');
}
define("OSTSCPINC",TRUE); //Make includes happy!
include_once(INCLUDE_DIR.'staff/'. $tpl);
