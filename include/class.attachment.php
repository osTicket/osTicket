<?php
/*********************************************************************
    class.attachment.php

    Attachment Handler - mainly used for lookup...doesn't save!

    Peter Rotich <peter@osticket.com>
    Copyright (c)  2006-2013 osTicket
    http://www.osticket.com

    Released under the GNU General Public License WITHOUT ANY WARRANTY.
    See LICENSE.TXT for details.

    vim: expandtab sw=4 ts=4 sts=4:
**********************************************************************/
require_once(INCLUDE_DIR.'class.ticket.php');
require_once(INCLUDE_DIR.'class.file.php');

class Attachment extends VerySimpleModel {
    static $meta = array(
        'table' => ATTACHMENT_TABLE,
        'pk' => array('id'),
        'select_related' => array('file'),
        'joins' => array(
            'draft' => array(
                'constraint' => array(
                    'type' => "'D'",
                    'object_id' => 'Draft.id',
                ),
            ),
            'file' => array(
                'constraint' => array(
                    'file_id' => 'AttachmentFile.id',
                ),
            ),
            'thread_entry' => array(
                'null' => true, // Form attachments have no thread entry.
                'constraint' => array(
                    'type' => "'H'",
                    'object_id' => 'ThreadEntry.id',
                ),
            ),
        ),
    );

    var $object;

    function getId() {
        return $this->id;
    }

    function getFileId() {
        return $this->file_id;
    }

    function getFile() {
        return $this->file;
    }

    function getFilename() {
        return $this->name ?: $this->file->name;
    }

    function getName() {
        return $this->getFilename();
    }

    function getHashtable() {
        return $this->ht;
    }

    function getInfo() {
        return $this->getHashtable();
    }

    function getObject() {

        if (!isset($this->object))
            $this->object = ObjectModel::lookup(
                    $this->ht['object_id'], $this->ht['type']);

        return $this->object;
    }

    /** Check the current owner of a private thread or form attachment. */
    function canDownload($staff, $client) {
        if ($this->type == 'H') {
            if (!($entry = ThreadEntry::lookup($this->object_id))
                    || !($thread = $entry->getThread()))
                return false;

            // Hidden entries are no longer visible in either thread view.
            if (!self::canSeeEntry($entry->flags, $entry->getType(), $staff))
                return false;

            return self::canAccessOwner($thread->getObjectType(),
                $thread->getObjectId(), $staff, $client, false);
        }

        if ($this->type != 'E')
            return null;

        // Form attachments use CRC32(field ID, entry ID) as object_id. Verify
        // both that key and the saved answer's file ID before trusting its
        // parent. CRC32 alone is not a unique ownership relationship.
        $objectId = (int) $this->object_id;
        $fileId = (int) $this->file_id;
        $sql = 'SELECT answer.value, entry.object_type, entry.object_id'
            .' FROM '.FORM_ANSWER_TABLE.' answer'
            .' JOIN '.FORM_ENTRY_TABLE.' entry ON entry.id=answer.entry_id'
            ." WHERE CRC32(CONCAT('E', answer.field_id, answer.entry_id))=$objectId";
        if (!($result = db_query($sql)))
            return false;

        while ($row = db_fetch_array($result)) {
            $files = JsonDataParser::decode($row['value']);
            if (is_array($files) && array_key_exists($fileId, $files)
                    && self::canAccessOwner($row['object_type'],
                        $row['object_id'], $staff, $client, true))
                return true;
        }
        return false;
    }

    /** Check shared-file references without loading the entire ORM relation. */
    static function canDownloadFromParents($fileId, $staff, $client) {
        $fileId = (int) $fileId;
        $afterObjectId = null;
        $afterAttachmentId = null;
        // Keep models already loaded by the request. Discard models hydrated
        // solely for a completed page of permission checks.
        $cache = ModelInstanceManager::$objectCache;
        $lastDenied = null;
        try {
            $refs = static::objects()->filter(array('file_id' => $fileId,
                'type__in' => array('H', 'E')));
            if ($staff instanceof Staff && !$client) {
                $entries = ThreadEntry::objects()->filter(array('attachments__file_id' => $fileId,
                        'thread__object_type__in' => array(ObjectModel::OBJECT_TYPE_TICKET,
                            ObjectModel::OBJECT_TYPE_CHILD_TICKET)))
                    ->exclude(array('flags__hasbit' => ThreadEntry::FLAG_HIDDEN))
                    ->order_by(false)->values_flat('id')->limit(1);
                foreach (Ticket::staffAttachmentTicketSets($staff) as $tickets) {
                    if ($entries->copy()->filter(array('thread__object_id__in' => $tickets))->exists(true))
                        return true;
                }
                // All ticket parents were checked. Preserve the separate form,
                // task and directory permission rules for any remaining parents.
                $others = ThreadEntry::objects()->filter(array('thread__object_type__in' => array(
                        ObjectModel::OBJECT_TYPE_TASK, ObjectModel::OBJECT_TYPE_USER,
                        ObjectModel::OBJECT_TYPE_ORG)))->order_by(false)->values_flat('id');
                $refs->filter(Q::any(array('type' => 'E', 'object_id__in' => $others)));
            }
            do {
                // Upgraded tenants can have multiple reference types at the same object ID.
                $page = $refs->copy();
                if ($afterObjectId !== null)
                    $page->filter(Q::any(array('object_id__gt' => $afterObjectId,
                        new Q(array('object_id' => $afterObjectId, 'id__gt' => $afterAttachmentId)))));
                $rows = $page->order_by('object_id', 'id')
                    ->values_flat('object_id', 'id', 'type', 'thread_entry__flags',
                        'thread_entry__type', 'thread_entry__thread__object_type',
                        'thread_entry__thread__object_id')
                    ->limit(256)->all();
                $checked = $ticketIds = array();
                foreach ($rows as list($afterObjectId, $afterAttachmentId, $type,
                        $flags, $entryType, $ownerType, $ownerId)) {
                    if ($type == 'E') {
                        $ref = static::__hydrate(array('type' => 'E',
                            'object_id' => $afterObjectId, 'file_id' => $fileId));
                        if ($ref->canDownload($staff, $client))
                            return true;
                        continue;
                    }
                    if (!$ownerId || !self::canSeeEntry($flags, $entryType, $staff))
                        continue;
                    $key = $ownerType.'.'.$ownerId;
                    if ($key === $lastDenied || isset($checked[$key]))
                        continue;
                    if ($ownerType == ObjectModel::OBJECT_TYPE_TICKET
                            || $ownerType == ObjectModel::OBJECT_TYPE_CHILD_TICKET)
                        $ticketIds[] = $ownerId;
                    elseif (self::canAccessOwner($ownerType, $ownerId, $staff, $client, false))
                        return true;
                    $checked[$key] = true;
                    $lastDenied = $key;
                }
                if ($ticketIds && Ticket::canAccessAny($ticketIds, $staff, $client))
                    return true;
                ModelInstanceManager::$objectCache = $cache;
            } while (count($rows) == 256);
        } catch (InconsistentModelException $e) {
            return false;
        } finally {
            ModelInstanceManager::$objectCache = $cache;
        }
        return false;
    }

    private static function canSeeEntry($flags, $type, $staff) {
        return !($flags & ThreadEntry::FLAG_HIDDEN) && ($staff || $type != 'N');
    }

    private static function canAccessOwner($type, $id, $staff, $client,
            $form) {
        if ($type == ObjectModel::OBJECT_TYPE_TICKET
                || (!$form && $type == ObjectModel::OBJECT_TYPE_CHILD_TICKET)) {
            $ticket = Ticket::lookup($id);
            return $ticket && (($staff && $ticket->checkStaffPerm($staff))
                || ($client && $ticket->checkUserAccess($client)));
        }
        if ($type == ObjectModel::OBJECT_TYPE_TASK) {
            $task = Task::lookup($id);
            return $task && $staff && $task->checkStaffPerm($staff);
        }
        if ($type == ObjectModel::OBJECT_TYPE_USER)
            return ($staff && $staff->hasPerm(User::PERM_DIRECTORY))
                || ($client && $client->getId() == $id);
        if ($type == ObjectModel::OBJECT_TYPE_ORG)
            return $staff && $staff->hasPerm(User::PERM_DIRECTORY);
        // Other form owners (such as company and list entries) are managed
        // in admin interfaces rather than the agent directory.
        return $form && $staff && $staff->isAdmin();
    }

    static function lookupByFileHash($hash, $objectId=0) {
        $file = static::objects()
            ->filter(array('file__key' => $hash));

        if ($objectId)
            $file->filter(array('object_id' => $objectId));

        return $file->first();
    }

    static function lookup($var, $objectId=0) {
        return (is_string($var))
            ? static::lookupByFileHash($var, $objectId)
            : parent::lookup($var);
    }
}

class GenericAttachments
extends InstrumentedList {

    var $lang;

    function getId() { return $this->key['object_id']; }
    function getType() { return $this->key['type']; }
    function getMimeType() { return $this->getType(); }
    /**
     * Drop attachments whose file_id values are not in the included list,
     * additionally, add new files whose IDs are in the list provided.
     */
    function keepOnlyFileIds($ids, $inline=false, $lang=false) {
        if (!$ids) $ids = array();
        foreach ($this as $A) {
            if (!isset($ids[$A->file_id]) && $A->lang == $lang && $A->inline == $inline)
                // Not in the $ids list, delete
                $this->remove($A);
            unset($ids[$A->file_id]);
        }
        $attachments = array();
        // Format $new for upload() with new name
        foreach ($ids as $id=>$value) {
            if (is_array($value)) list('id' => $id, 'name' => $value) = $value;
            $attachments[] = array(
                    'id' => $id,
                    'name' => $value
                );
        }
        // Everything remaining in $attachments is truly new
        $this->upload($attachments, $inline, $lang);
    }

    function upload($files, $inline=false, $lang=false) {
        $i=array();
        if (!is_array($files))
            $files = array($files);
        foreach ($files as $file) {
            if (is_numeric($file))
                $fileId = $file;
            elseif (is_array($file) && isset($file['id']) && $file['id'])
                $fileId = $file['id'];
            elseif (isset($file['tmp_name']) && ($F = AttachmentFile::upload($file)))
                $fileId = $F->getId();
            elseif ($F = AttachmentFile::create($file))
                $fileId = $F->getId();
            else
                continue;

            $_inline = isset($file['inline']) ? $file['inline'] : $inline;

            // Check if Attachment exists
            if ($F && $this->key)
                $existing = Attachment::objects()->filter(array(
                    'file__key' => $F->key,
                    'object_id' => $this->key['object_id'],
                    'type' => $this->key['type']
                ))->first();

            $att = $this->add(isset($existing) ? $existing : new Attachment(array(
                'file_id' => $fileId,
                'inline' => $_inline ? 1 : 0,
            )));

            // Record varying file names in the attachment record
            if (is_array($file) && isset($file['name'])) {
                $filename = $file['name'];
            }
            if ($filename) {
                // This should be a noop since the ORM caches on PK
                $file = $F ?: AttachmentFile::lookup($fileId);
                // XXX: This is not Unicode safe
                if ($file && 0 !== strcasecmp($file->name, $filename))
                    $att->name = $filename;
            }
            if ($lang)
                $att->lang = $lang;

            // File may already be associated with the draft (in the
            // event it was deleted and re-added)
            $att->save();
            $i[] = $fileId;
        }
        return $i;
    }

    function save($file, $inline=true) {
        $ids = $this->upload($file, $inline);
        return $ids[0];
    }

    function getInlines($lang=false) { return $this->_getList(false, true, $lang); }
    function getSeparates($lang=false) { return $this->_getList(true, false, $lang); }
    function getAll($lang=false) { return $this->_getList(true, true, $lang); }
    function count($lang=false): int { return count($this->getSeparates($lang)); }

    function _getList($separates=false, $inlines=false, $lang=false) {
        $base = $this;

        if ($separates && !$inlines)
            $base = $base->filter(array('inline' => 0));
        elseif (!$separates && $inlines)
            $base = $base->filter(array('inline' => 1));

        if ($lang)
            $base = $base->filter(array('lang' => $lang));

        return $base;
    }

    function delete($file_id) {
        return $this->objects()->filter(array('file_id'=>$file_id))->delete();
    }

    function deleteAll($inline_only=false){
        if ($inline_only)
            return $this->objects()->filter(array('inline' => 1))->delete();

        return parent::expunge();
    }

    function deleteInlines() {
        return $this->deleteAll(true);
    }

    static function forIdAndType($id, $type) {
        return new static(array(
            'Attachment',
            array('object_id' => $id, 'type' => $type)
        ));
    }
}
?>
