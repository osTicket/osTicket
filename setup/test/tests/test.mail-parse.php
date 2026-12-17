<?php

require_once 'mockdb.php';

require_once INCLUDE_DIR.'class.validator.php';
require_once INCLUDE_DIR.'class.auth.php';
require_once INCLUDE_DIR.'class.staff.php';
require_once INCLUDE_DIR.'class.email.php';
require_once INCLUDE_DIR.'class.format.php';
require_once INCLUDE_DIR.'class.thread.php';

class TestMailParsing extends Test {
    var $name = "Mail parsing library tests";

    function testAttachmentContentIds() {
        $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=');
        $cases = array(
            'single' => array("Content-ID: <Logo@example.test>\r\n", 'Logo@example.test'),
            'repeated' => array("Content-ID: <Logo@example.test>\r\n"
                ."Content-Id: <Logo@example.test>\r\n", 'Logo@example.test'),
            'empty then valid' => array("Content-ID: <>\r\n"
                ."Content-ID: <Logo@example.test>\r\n", 'Logo@example.test'),
            'reversed brackets' => array("Content-ID: >Logo@example.test<\r\n"
                ."Content-ID: <Logo@example.test>\r\n", false),
            'conflicting' => array("Content-ID: <Logo@example.test>\r\n"
                ."Content-ID: <other@example.test>\r\n", false),
            'missing' => array('', false),
        );
        foreach ($cases as $name => $case) {
            list($headers, $expected) = $case;
            $raw = "From: sender@example.test\r\n"
                ."To: support@example.test\r\n"
                ."MIME-Version: 1.0\r\n"
                ."Content-Type: multipart/related; boundary=parts\r\n\r\n"
                ."--parts\r\nContent-Type: text/html\r\n\r\n"
                ."<p>Test</p><img src=\"cid:Logo@example.test\">\r\n"
                ."--parts\r\nContent-Type: image/png\r\n"
                ."Content-Disposition: inline; filename=\"logo.png\"\r\n"
                .$headers
                ."Content-Transfer-Encoding: base64\r\n\r\n"
                .base64_encode($image)."\r\n--parts--\r\n";

            $parser = new Mail_Parse($raw);
            $this->assert($parser->decode(), "Unable to decode $name Content-ID");
            $body = $parser->getPart($parser->getStruct(), 'text/html');
            $this->assert(Format::getInlineImageCids($body) === array('Logo@example.test'),
                "$name Content-ID changed the message body");
            $files = $parser->getAttachments();
            $this->assert(count($files) === 1, "$name Content-ID changed the attachment count");
            $this->assert($files[0]['cid'] === $expected, "Unexpected $name Content-ID");
            $this->assert($files[0]['name'] === 'logo.png' && $files[0]['data'] === $image,
                "$name Content-ID changed the attachment");
        }
    }

    function testRecipients() {
        db_connect(new MockDbSource());
        $email = <<<EOF
Delivered-To: jared@osticket.com
Received: by 10.60.55.168 with SMTP id t8csp161432oep;
        Fri, 7 Feb 2014 22:11:19 -0800 (PST)
X-Received: by 10.182.18.9 with SMTP id s9mr16356699obd.15.1391839879167;
        Fri, 07 Feb 2014 22:11:19 -0800 (PST)
Return-Path: <mailer@greezybacon.supportsystem.com>
To: jared@osticket.com
Subject: =?utf-8?Q?System_test_email_=C2=AE?=
Content-Type: multipart/alternative;
 boundary="=_28022448a1f58a3af7edf57ff2e3af44"
From: "Support" <help@supportsystem.com>
Date: Sat, 08 Feb 2014 01:11:18 -0500
Message-ID: <Syke6-g24hwuTu77-help@supportsystem.com>
MIME-Version: 1.0

--=_28022448a1f58a3af7edf57ff2e3af44
Content-Transfer-Encoding: base64
Content-Type: text/plain; charset=utf-8

Q2hlZXJzISE=
--=_28022448a1f58a3af7edf57ff2e3af44
Content-Transfer-Encoding: base64
Content-Type: text/html; charset=utf-8

Q2hlZXJzISE=
--=_28022448a1f58a3af7edf57ff2e3af44--
EOF;

        $parser = new EmailDataParser();
        $result = $parser->parse($email);
        $this->assert(count($result['recipients']) == 1, 'Expected 1 recipient');
        $this->assert($result['recipients'][0]['source'] == 'delivered-to',
            'Delivered-To header used as a collaborator');
    }
}
return 'TestMailParsing';
?>
