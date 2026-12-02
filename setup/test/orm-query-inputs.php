#!/usr/bin/env php
<?php

// A small standalone regression test: the legacy test harness cannot load
// class.thread.php on PHP 8 because it declares a class named Event.
define('INCLUDE_DIR', dirname(__FILE__).'/../../include/');
require_once INCLUDE_DIR.'class.orm.php';

function checkQuery($actual, $expected) {
    if ($actual !== $expected) {
        fwrite(STDERR, "Expected: ".var_export($expected, true)."\n"
            ."Actual: ".var_export($actual, true)."\n");
        exit(1);
    }
}

$value = '1) OR 1=1 -- ';
$compiler = new MySqlCompiler();
checkQuery($compiler->__find_in_set('ticket_id', $value),
    'FIND_IN_SET(:1, ticket_id)');
checkQuery($compiler->params, array($value));

$compiler = new MySqlCompiler();
checkQuery($compiler->__find_in_set('ticket_id', array('1', '2')),
    '(FIND_IN_SET(:1, ticket_id) OR FIND_IN_SET(:2, ticket_id))');
checkQuery($compiler->params, array('1', '2'));

// A third range element used to bypass parameter binding. HTTP clients can
// supply it through nested form fields, so it must not change SQL structure.
$compiler = new MySqlCompiler();
checkQuery($compiler->__range('staff_id', array('0', '1 OR 1=1', true)),
    'staff_id BETWEEN :1 AND :2');
checkQuery($compiler->params, array('0', '1 OR 1=1'));

$compiler = new MySqlCompiler();
checkQuery($compiler->__range('created', array('2026-11-01', '2026-11-27')),
    'created BETWEEN :1 AND :2');
checkQuery($compiler->params, array('2026-11-01', '2026-11-27'));

// Internal report queries may still pass deliberately constructed SQL
// expressions, but must mark them explicitly rather than via an array flag.
$compiler = new MySqlCompiler();
checkQuery($compiler->__range('created', array(
    new SqlCode('FROM_UNIXTIME(1)'), new SqlCode('FROM_UNIXTIME(2)'))),
    'created BETWEEN FROM_UNIXTIME(1) AND FROM_UNIXTIME(2)');
checkQuery($compiler->params, array());

echo "ORM intersect and range inputs are bound\n";
