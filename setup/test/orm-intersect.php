#!/usr/bin/env php
<?php

// A small standalone regression test: the legacy test harness cannot load
// class.thread.php on PHP 8 because it declares a class named Event.
define('INCLUDE_DIR', dirname(__FILE__).'/../../include/');
require_once INCLUDE_DIR.'class.orm.php';

function checkIntersect($actual, $expected) {
    if ($actual !== $expected) {
        fwrite(STDERR, "Expected: ".var_export($expected, true)."\n"
            ."Actual: ".var_export($actual, true)."\n");
        exit(1);
    }
}

$value = '1) OR 1=1 -- ';
$compiler = new MySqlCompiler();
checkIntersect($compiler->__find_in_set('ticket_id', $value),
    'FIND_IN_SET(:1, ticket_id)');
checkIntersect($compiler->params, array($value));

$compiler = new MySqlCompiler();
checkIntersect($compiler->__find_in_set('ticket_id', array('1', '2')),
    '(FIND_IN_SET(:1, ticket_id) OR FIND_IN_SET(:2, ticket_id))');
checkIntersect($compiler->params, array('1', '2'));

echo "ORM intersect inputs are bound\n";
