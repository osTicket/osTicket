<?php
/*********************************************************************
    file.php

    File download facilitator for clients

    Peter Rotich <peter@osticket.com>
    Jared Hancock <jared@osticket.com>
    Copyright (c)  2006-2014 osTicket
    http://www.osticket.com

    Released under the GNU General Public License WITHOUT ANY WARRANTY.
    See LICENSE.TXT for details.

    vim: expandtab sw=4 ts=4 sts=4:
**********************************************************************/
require('client.inc.php');
require_once(INCLUDE_DIR.'class.file.php');

//Basic checks
if (!$_GET['key']
    || !$_GET['signature']
    || !$_GET['expires']
    || !($file = AttachmentFile::lookupByHash($_GET['key']))
) {
    Http::response(404, __('Unknown or invalid file'));
}

$attachment = null;
$type = '';
if (isset($_GET['id'])) {
    if (!ctype_digit((string) $_GET['id'])
            || !($attachment = $file->getAttachmentReference(array(
                    'id' => $_GET['id']))))
        Http::response(404, __('Unknown or invalid file'));
    $type = $attachment->type;
}

$publicAttachment = false;
if ($type == 'P' && ($page = Page::lookup($attachment->object_id)))
    // Active content also includes staff and client email templates.
    $publicAttachment = $page->isActive()
        && in_array($page->getType(), [
            'landing', 'offline', 'thank-you', 'other',
            'banner-staff', 'banner-client',
            'registration-confirm', 'registration-thanks',
        ], true);
elseif ($type == 'F' && ($faq = FAQ::lookup($attachment->object_id)))
    $publicAttachment = $faq->isPublished();

// Enforce security settings if enabled.
if ($cfg->isAuthRequiredForFiles()
        // Public FAQ & Page files are allowed without login.
        && !$publicAttachment
        // Check user login
        && !$thisuser
        // Check staff login
        && !StaffAuthenticationBackend::getUser()
        ) {

    // Try and determine if an agent is viewing the page / file
    if (strpos($_SERVER['HTTP_REFERER'], ROOT_PATH .  'scp/') !== false) {
        $_SESSION['_staff']['auth']['dest'] = Http::refresh_url();
        Http::redirect(ROOT_PATH.'scp/login.php');
    } else {
        require 'secure.inc.php';
    }
}


// Validate session access hash - we want to make sure the link is FRESH!
// and the user has access to the parent ticket!!
if ($file->verifySignature($_GET['signature'], $_GET['expires'])) {
    // The signature proves the URL is fresh; it does not prove that the
    // holder can still see the ticket or task containing this file.
    $staff = StaffAuthenticationBackend::getUser();
    $access = $publicAttachment ? AttachmentFile::DOWNLOAD_PUBLIC
        : $file->getDownloadAccess($staff, $thisclient, $attachment);
    if ($access === false)
        Http::response(403, __('Access Denied'));
    $private = $access === AttachmentFile::DOWNLOAD_PRIVATE;

    try {
        if (($s = @$_GET['s']) && $file->isInlineSafeImage())
            return $file->display($s, 86400, $private);

        // Download the file..
        $filename = $attachment ? $attachment->name : $file->getName();
        $disposition = @$_GET['disposition'] ?: false;
        $file->download($filename, $disposition, @$_GET['expires'],
            $private);
    }
    catch (Exception $ex) {
        $ost->logError(__('File download error'), $ex->getMessage());
        Http::response(500, __('Unable to retrieve the requested file'));
    }
}
// else
Http::response(404, __('Unknown or invalid file'));
