<?php

/**
 * Class: Draft
 *
 * Defines a simple draft-saving mechanism for osTicket which supports draft
 * fetch and update via an ajax mechanism (include/ajax.draft.php).
 *
 * Fields:
 * id - (int:auto:pk) Draft ID number
 * body - (text) Body of the draft
 * namespace - (string) Identifier of draft grouping — useful for multiple
 *      drafts on the same document by different users
 * staff_id - (int:null) Staff owner of the draft
 * extra - (text:json) Extra attributes of the draft
 * created - (date) Date draft was initially created
 * updated - (date:null) Date draft was last updated
 */
class Draft extends VerySimpleModel {

    const GUEST_OWNER_ID = 1 << 31;

    static $meta = array(
        'table' => DRAFT_TABLE,
        'pk' => array('id'),
        'joins' => array(
            'attachments' => array(
                'constraint' => array(
                    "'D'" => 'Attachment.type',
                    'id' => 'Attachment.object_id',
                ),
                'list' => true,
                'null' => true,
                'broker' => 'GenericAttachments',
            ),
        ),
    );

    function getId() { return $this->id; }
    function getBody() { return $this->body; }
    function getStaffId() { return $this->staff_id; }
    function getNamespace() { return $this->namespace; }

    static protected function getCurrentUserId() {
        global $thisstaff, $thisclient;
        
        $user = $thisstaff ?: $thisclient;
        if ($user)
            return $user->getId();

        return self::GUEST_OWNER_ID;
    }

    /** Files which a client can reuse in a draft or web ticket message. */
    static function getClientAllowedFileIds($ticketId=0, $draft=null) {
        global $thisclient;

        $ids = array();
        $ticketId = (int) $ticketId;
        if ($draft instanceof Draft
                && $draft->getStaffId() == self::getCurrentUserId()
                && in_array($draft->getNamespace(), array(
                    'ticket.client.' . $ticketId,
                    'ticket.client.' . substr(session_id(), -12)), true)) {
            foreach ($draft->attachments as $a)
                $ids[$a->getFileId()] = true;
        }

        if ($ticketId && $thisclient
                && ($ticket = Ticket::lookup($ticketId))
                && $ticket->checkUserAccess($thisclient)) {
            $res = db_query('SELECT DISTINCT a.file_id FROM '
                . ATTACHMENT_TABLE . ' a INNER JOIN '
                . THREAD_ENTRY_TABLE . ' e ON e.id=a.object_id'
                . ' WHERE a.type=' . db_input('H')
                . ' AND (e.type IN (' . db_input('M') . ','
                    . db_input('R') . ') OR e.user_id='
                    . (int) $thisclient->getId() . ')'
                . ' AND e.thread_id=' . (int) $ticket->getThreadId());
            while ($res && ($row = db_fetch_array($res)))
                $ids[$row['file_id']] = true;
        }

        return $ids;
    }

    static function getDraftAndDataAttrs($namespace, $id=0, $original='') {
        $draft_body = null;
        $attrs = array(sprintf('data-draft-namespace="%s"', Format::htmlchars($namespace)));
        $criteria = array(
            'namespace' => $namespace,
            'staff_id' => self::getCurrentUserId(),
        );
        if ($id) {
            $attrs[] = sprintf('data-draft-object-id="%s"', Format::htmlchars($id));
            $criteria['namespace'] .= '.' . $id;
        }
        if ($draft = static::objects()->filter($criteria)->first()) {
            $attrs[] = sprintf('data-draft-id="%s"', $draft->getId());
            $draft_body = $draft->getBody();
        }
        $allowedFileIds = null;
        if ($namespace == 'ticket.client') {
            $ticketId = $id == substr(session_id(), -12) ? 0 : (int) $id;
            $allowedFileIds = static::getClientAllowedFileIds($ticketId,
                $draft ?: null);
        }
        $attrs[] = sprintf('data-draft-original="%s"',
            Format::viewableImages($original, [], true, $allowedFileIds));

        return array(Format::viewableImages($draft_body, [], true,
            $allowedFileIds),
            implode(' ', $attrs));
    }

    static function getAttachmentIds($body=false, $allowedFileIds=null) {
        $attachments = array();
        $body = Format::localizeInlineImages($body);
        $matches = array();
        if (preg_match_all('/"cid:([\\w.-]{32})"/', $body, $matches)) {
            $files = AttachmentFile::objects()
                ->filter(array('key__in' => $matches[1]));
            foreach ($files as $F) {
                if ($allowedFileIds !== null
                        && !isset($allowedFileIds[$F->getId()]))
                    continue;
                $attachments[] = array(
                    'id' => $F->getId(),
                    'name' => $F->getName(),
                    'inline' => true
                );
            }
        }
        return $attachments;
    }

    /*
     * Ensures that the inline attachments cited in the body of this draft
     * are also listed in the draft_attachment table. After calling this,
     * the ::getAttachments() function should correctly return all inline
     * attachments. This function should be called after creating a draft
     * with an existing body
     */
    function syncExistingAttachments() {
        $matches = array();
        if (!preg_match_all('/"cid:([\\w.-]{32})"/', $this->getBody(), $matches))
            return;

        // Purge current attachments
        $this->attachments->deleteInlines();
        foreach (AttachmentFile::objects()
            ->filter(array('key__in' => $matches[1]))
            as $F
        ) {
            $this->attachments->upload($F->getId(), true);
        }
    }

    function setBody($body) {
        // Change file.php urls back to content-id's
        $body = Format::sanitize($body, false,
            // Preserve annotation information, if any
            'img=data-annotations,data-orig-annotated-image-src');

        $this->body = $body ?: ' ';
        $this->updated = SqlFunction::NOW();
        return $this->save();
    }

    function delete() {
        $this->attachments->deleteAll();
        return parent::delete();
    }

    function isValid() {
        // Required fields
        return $this->namespace && isset($this->staff_id);
    }

    function save($refetch=false) {
        if (!$this->isValid())
            return false;

        return parent::save($refetch);
    }

    static function create($vars=false) {
        $attachments = @$vars['attachments'];
        unset($vars['attachments']);

        $vars['created'] = SqlFunction::NOW();
        $vars['staff_id'] = self::getCurrentUserId();
        $draft = new static($vars);

        // Cloned attachments ...
        if (false && $attachments && is_array($attachments))
            // XXX: This won't work until the draft is saved
            $draft->attachments->upload($attachments, true);

        return $draft;
    }

    static function lookupByNamespaceAndStaff($namespace, $staff_id) {
        return static::lookup(array(
            'namespace'=>$namespace,
            'staff_id'=>$staff_id
        ));
    }

    /**
     * Delete drafts saved for a particular namespace. If the staff_id is
     * specified, only drafts owned by that staff are deleted. Usually, if
     * closing a ticket, the staff_id should be left null so that all drafts
     * are cleaned up.
     */
    static function deleteForNamespace($namespace, $staff_id=false) {
        // Match exactly the same draft rows for references and draft deletion.
        // Callers may provide an explicit LIKE wildcard for a whole group.
        $attachments = Attachment::objects()
            ->filter(array('draft__namespace__like' => $namespace));
        if ($staff_id)
            $attachments->filter(array('draft__staff_id' => $staff_id));

        $attachments->delete();

        $criteria = array('namespace__like'=>$namespace);
        if ($staff_id)
            $criteria['staff_id'] = $staff_id;
        return static::objects()->filter($criteria)->delete();
    }

    static function cleanup() {
        // Keep drafts for two weeks (14 days)
        $expired = '(d.updated IS NULL AND datediff(now(), d.created) > 14)
            OR datediff(now(), d.updated) > 14';
        $deleted = db_query('DELETE d, a FROM '.DRAFT_TABLE.' d
            LEFT JOIN '.ATTACHMENT_TABLE." a
                ON a.type = 'D' AND a.object_id = d.id
            WHERE ".$expired);
        if (!$deleted)
            return false;

        // Remove references left by earlier cleanup runs as well.
        return db_query('DELETE a FROM '.ATTACHMENT_TABLE.' a
            LEFT JOIN '.DRAFT_TABLE." d ON d.id = a.object_id
            WHERE a.type = 'D' AND a.object_id > 0 AND d.id IS NULL");
    }
}

?>
