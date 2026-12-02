#!/usr/bin/env php
<?php

// Focused test for the real Thread::getEmailSender method without a database.
$stubs = sys_get_temp_dir().'/supportsystem-reply-test-'.getmypid();
mkdir($stubs);
foreach (array('class.ticket.php', 'class.draft.php', 'class.role.php') as $file)
    file_put_contents($stubs.'/'.$file, '<?php');
register_shutdown_function(function() use ($stubs) {
    foreach (array('class.ticket.php', 'class.draft.php', 'class.role.php') as $file)
        unlink($stubs.'/'.$file);
    rmdir($stubs);
});
define('INCLUDE_DIR', $stubs.'/');

foreach (array('THREAD_TABLE', 'THREAD_ENTRY_TABLE', 'THREAD_ENTRY_EMAIL_INFO_TABLE',
    'THREAD_ENTRY_MERGE_INFO_TABLE', 'THREAD_REFERRAL_TABLE', 'THREAD_EVENT_TABLE',
    'THREAD_EVENT_TYPE_TABLE') as $name)
    define($name, $name);

class VerySimpleModel {}
class InstrumentedList {}
class RolePermission {
    static function register($name, $permissions) {}
}
interface Searchable {}
interface TemplateVariable {}
class Ticket {
    static $message;
    static function lookupByNumber($number) {
        return $number === '435678' ? new self() : null;
    }
    function getUserId() { return 1; }
    function getThreadId() { return 7; }
    function getLastMessage() { return self::$message; }
}
class Task {}
class User {
    static $address = array();
    static function lookupByEmail($email) {
        return isset(self::$address[$email]) ? new self(self::$address[$email]) : null;
    }
    static function lookup($criteria) {
        return self::lookupByEmail($criteria['emails__address']);
    }
    private $id;
    function __construct($id) { $this->id = $id; }
    function getId() { return $this->id; }
}
class Collaborator {
    const FLAG_ACTIVE = 1;
    static $record = null;
    static function lookup($criteria) {
        $record = self::$record;
        if (!$record || $record['user_id'] !== $criteria['user_id']
            || $record['thread_id'] !== $criteria['thread_id'])
            return null;
        if (isset($criteria['flags__hasbit'])
            && !($record['flags'] & $criteria['flags__hasbit']))
            return null;
        return $record;
    }
}
class Staff {
    static function getIdByEmail($email) { return 0; }
}

require dirname(__DIR__, 2).'/include/class.thread.php';

class ReplyTestThread extends Thread {
    function getObject() { return new Ticket(); }
    function getId() { return 7; }
}

function check($condition, $message) {
    if (!$condition) {
        fwrite(STDERR, $message."\n");
        exit(1);
    }
}

$thread = new ReplyTestThread();
User::$address['owner@example.test'] = 1;
User::$address['collab@example.test'] = 2;
User::$address['other@example.test'] = 3;

$owner = Thread::getEmailSender($thread, 'owner@example.test');
check($owner['userClass'] === 'U' && $owner['userId'] === 1,
    'Ticket owner should be accepted');

Collaborator::$record = array('user_id' => 2, 'thread_id' => 7, 'flags' => 1);
$active = Thread::getEmailSender($thread, 'collab@example.test');
check($active['userClass'] === 'C' && $active['userId'] === 2,
    'Active collaborator should be accepted');

Collaborator::$record['flags'] = 0;
$passive = Thread::getEmailSender($thread, 'collab@example.test');
check(is_array($passive) && $passive['userClass'] === 'C'
    && $passive['userId'] === 2,
    'Passive collaborator should be accepted');

Ticket::$message = new ThreadEntry();
$mailinfo = array('mid' => '', 'in-reply-to' => '', 'references' => '',
    'message' => '', 'subject' => 'Re: [#435678]',
    'email' => 'collab@example.test');
check(ThreadEntry::lookupByEmailHeaders($mailinfo) === Ticket::$message
    && $mailinfo['userClass'] === 'C',
    'Passive collaborator should match the ticket number fallback');

check(Thread::getEmailSender($thread, 'other@example.test') === false,
    'Unrelated user should be rejected');
$mailinfo = array('mid' => '', 'in-reply-to' => '', 'references' => '',
    'message' => '', 'subject' => 'Re: [#435678]',
    'email' => 'other@example.test');
check(ThreadEntry::lookupByEmailHeaders($mailinfo) === null,
    'Unrelated user should not match the ticket number fallback');
Collaborator::$record = array('user_id' => 2, 'thread_id' => 8, 'flags' => 0);
check(Thread::getEmailSender($thread, 'collab@example.test') === false,
    'Collaborator on another thread should be rejected');
Collaborator::$record = null;
check(Thread::getEmailSender($thread, 'collab@example.test') === false,
    'Removed collaborator should be rejected');
$mailinfo = array('mid' => '', 'in-reply-to' => '', 'references' => '',
    'message' => '', 'subject' => 'Re: [#435678]',
    'email' => 'collab@example.test');
check(ThreadEntry::lookupByEmailHeaders($mailinfo) === null,
    'Removed collaborator should not match the ticket number fallback');

echo "Owner, active, passive, unrelated, removed: passed\n";
