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
if (isset($_GET['id']) || !$_GET['key']
    || !$_GET['signature']
    || !$_GET['expires']
    || !($file = AttachmentFile::lookupByHash($_GET['key']))
) {
    Http::response(404, __('Unknown or invalid file'));
}

$attachmentId = $file->getVerifiedAttachmentId($_GET['signature'], $_GET['expires']);
if ($attachmentId === false)
    Http::response(404, __('Unknown or invalid file'));

$attachment = null;
if ($attachmentId) {
    $attachment = $file->getAttachmentReference(array('id' => $attachmentId));
    if (!$attachment)
        Http::response(404, __('Unknown or invalid file'));
}

$staff = StaffAuthenticationBackend::getUser();
$access = $file->getDownloadAccess($staff, $thisclient, $attachment);

// Enforce security settings if enabled.
if ($cfg->isAuthRequiredForFiles()
        // Check user login
        && !$thisuser
        // Check staff login
        && !$staff
        && $access !== AttachmentFile::DOWNLOAD_PRIVATE
        ) {

    // Try and determine if an agent is viewing the page / file
    if (strpos($_SERVER['HTTP_REFERER'], ROOT_PATH .  'scp/') !== false) {
        $_SESSION['_staff']['auth']['dest'] = Http::refresh_url();
        Http::redirect(ROOT_PATH.'scp/login.php');
    } else {
        require 'secure.inc.php';
    }
} elseif ($cfg->isAuthRequiredForFiles() && $thisclient) {
    // If the file is a ticket attachment, only let Users associated with the
    // ticket view the file. Helps prevent shared XSS attachments.
    $attachment = $file->attachments->findFirst();
    if (($thread = $attachment->getObject()->getThread()) && $thread->getObjectType() == 'T') {
        $recipients = $thread->getObject()->getRecipients();
        foreach($recipients as $r) {
            $allowed[] = $r->getEmail();
        }
        if (!in_array($thisclient->getEmail(), $allowed))
            return Http::response(401, __('Unauthorized: You do not have permission to view this file.'));
    }
}

if ($access === false)
    Http::response(403, __('Access Denied'));
$private = $access === AttachmentFile::DOWNLOAD_PRIVATE;

try {
    if (($s = @$_GET['s']) && $file->isInlineSafeImage())
        return $file->display($s, max(0, $_GET['expires'] - Misc::gmtime()), $private);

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
