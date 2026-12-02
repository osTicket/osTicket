<?php

// Analyzer input only. The undefined inputs are the expected diagnostics.
function variableWrites($text, $reader, $array) {
    if (preg_match('/a/', trim($text, ' '), $matches))
        print $matches[0];
    \parse_str($text, $fields);
    print $fields['name'];
    exec('true', $lines, $status);
    proc_open('true', [], $pipes);
    consume($lines, $status, $pipes);
    [$left, $right] = explode(',', $text);
    print $left . $right;

    preg_match('/a/', $missingInput, $otherMatches);
    $reader->preg_match('/a/', $text, $methodArgument);
    OtherReader::parse_str($text, $staticArgument);
    parse_str(strtoupper($nestedInput), $parsed);
    $destinations = [];
    preg_match('/a/', $text, $destinations[$index]);
    consume($unknown);
    $array[$missingIndex] = 1;
    consume([$arrayInput], $parsed);
}
