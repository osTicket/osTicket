<?php
require_once "class.test.php";

class JsSyntaxTest extends Test {
    var $name = "JavaScript Syntax Checks";

    function testLintErrors() {
        $version = array();
        $exit = 0;
        exec('node --version 2>&1', $version, $exit);
        if ($exit != 0) {
            $this->fail('', 0, 'Node.js is required for JavaScript syntax checks');
            return;
        }

        foreach (static::getAllScripts('*.js') as $s) {
            $output = array();
            $exit = 0;
            exec('node --check ' . escapeshellarg($s) . ' 2>&1', $output, $exit);
            if ($exit != 0)
                $this->fail($s, 0, implode("\n", $output));
            else
                $this->pass();
        }
    }
}

return 'JsSyntaxTest';
?>
