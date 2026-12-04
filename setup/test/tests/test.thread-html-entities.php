<?php

require_once INCLUDE_DIR.'class.thread.php';

class ThreadHtmlEntitiesTestConfig {
    function getIframeWhitelist() {
        return array();
    }

    function allowExternalImages() {
        return false;
    }
}

class TestThreadHtmlEntities extends Test {
    var $name = 'Thread HTML entity handling';
    var $previousConfig;

    function setup() {
        $this->previousConfig = $GLOBALS['cfg'] ?? null;
        $GLOBALS['cfg'] = new ThreadHtmlEntitiesTestConfig();
    }

    function teardown() {
        $GLOBALS['cfg'] = $this->previousConfig;
    }

    function testLiteralTagsAndRichFormatting() {
        $submitted = '<p>Literal &lt;b&gt;bold&lt;/b&gt; and <strong>rich</strong>.</p>';
        $stored = ThreadEntryBody::clean($submitted, 'html');
        $body = new HtmlThreadEntryBody($stored,
            array('strip-embedded' => false, 'balanced' => true));

        $this->assertEqual($stored, $submitted,
            'Saving must keep typed tag characters escaped and preserve rich formatting');
        $this->assertEqual($body->display('email'), $submitted,
            'Email output must keep typed tags as text and rich tags as markup');
        $this->assertEqual($body->display(), $submitted,
            'Thread output must keep typed tags as text and rich tags as markup');
    }

    function testEscapedImageAndOldStoredEntities() {
        $submitted = '<p>&lt;img src="https://example.com/x.png"&gt;</p>';
        $stored = ThreadEntryBody::clean($submitted, 'html');
        $body = new HtmlThreadEntryBody($stored,
            array('strip-embedded' => false, 'balanced' => true));

        $this->assertEqual($stored, $submitted,
            'Typed image markup must not become a stored image');
        $this->assertEqual($body->display('email'), $submitted,
            'Email output must not turn escaped image text into an image');
        $this->assert(strpos($body->display(), '<img') === false,
            'Thread output must not contain a real image element');

        $old = new HtmlThreadEntryBody('&lt;b&gt;old&lt;/b&gt;',
            array('strip-embedded' => false, 'balanced' => true));
        $this->assertEqual($old->display('email'), '&lt;b&gt;old&lt;/b&gt;',
            'Old stored entities must not be decoded into markup');
    }

    function testPreviouslyStoredMixedHtml() {
        $stored = '<p>Existing <b>rich</b> and &lt;i&gt;literal&lt;/i&gt;</p>';
        $old = new HtmlThreadEntryBody($stored,
            array('strip-embedded' => false, 'balanced' => true));

        $this->assertEqual($old->display('email'), $stored,
            'Previously stored rich tags and escaped text retain their meaning');
    }

    function testRenderTimeSanitizationStillApplies() {
        $old = new HtmlThreadEntryBody(
            '<style>body{color:red}</style><p>safe</p>',
            array('strip-embedded' => false, 'balanced' => true));
        $this->assertEqual($old->display('email'), '<p>safe</p>',
            'Old stored style content must still be removed at display');

        $submitted = '<img src="https://example.com/x.png" onerror="alert(1)">';
        $stored = ThreadEntryBody::clean($submitted, 'html');
        $this->assert(strpos($stored, 'onerror') === false,
            'Real HTML must still be sanitized on save');
    }
}

return 'TestThreadHtmlEntities';
?>
