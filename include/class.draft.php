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

    /** References the current portal user may reuse on this ticket or from this draft. */
    static function getClientAttachmentReferences($ticketId=0, $draft=null) {
        global $thisclient;

        $scope = Q::any(['id' => 0]);
        $ticketId = (int) $ticketId;
        if ($draft instanceof Draft && !empty($_SESSION[':draftUploads'])
                && $draft->getStaffId() == self::getCurrentUserId()
                && in_array($draft->getNamespace(), [
                    'ticket.client.'.$ticketId,
                    'ticket.client.'.substr(session_id(), -12)], true)) {
            $scope->add(Q::all(['type' => 'D', 'object_id' => $draft->getId(),
                'id__in' => array_keys($_SESSION[':draftUploads'])]));
        }

        if ($ticketId && $thisclient && ($ticket = Ticket::lookup($ticketId))
                && $ticket->checkUserAccess($thisclient)) {
            $scope->add(Q::all([
                'type' => 'H', 'thread_entry__thread_id' => $ticket->getThreadId(),
                Q::not(['thread_entry__flags__hasbit' => ThreadEntry::FLAG_HIDDEN]),
                Q::not(['thread_entry__type' => 'N']),
                Q::any(['thread_entry__type__in' => ['M', 'R'],
                    'thread_entry__user_id' => $thisclient->getId()]),
            ]));
        }
        return Attachment::objects()->filter($scope)->order_by(false)->values('id');
    }

    static function clientImageReference($fileId, $id, $references) {
        $refs = $references->copy()->filter(['file_id' => $fileId]);
        if ($id !== null)
            $refs->filter(['id' => $id]);
        // A bare CID from an old draft can identify its source only if exactly one row qualifies.
        $rows = $refs->limit($id === null ? 2 : 1)->all();
        return count($rows) === 1 ? $rows[0]['id'] : null;
    }

    // Store the reference in a draft. When posting, the new entry gets its own reference.
    static function resolveClientImages($body, $references, $uploadedFileIds=null) {
        $allowed = $uploadedFileIds ?: [];
        $body = Format::mapCidImages($body, function($cid) use ($references, $uploadedFileIds, &$allowed) {
            if (!preg_match('/^([\w.-]{32})(?:\.([0-9]+))?$/D', $cid, $match))
                return null;
            if (!($file = AttachmentFile::lookup($match[1])))
                return 'src=""';
            $fileId = $file->getId();
            $id = $match[2] ?? null;
            if ($id === null && isset($uploadedFileIds[$fileId]))
                return null;
            if (!($id = self::clientImageReference($fileId, $id, $references)))
                return 'src=""';
            $allowed[$fileId] = true;
            return 'src="cid:'.$match[1].($uploadedFileIds === null ? '.'.$id : '').'"';
        });
        return [$body, $allowed];
    }

    static function getDraftAndDataAttrs($namespace, $id=0, $original='') {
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
        }
        $allowedFileIds = null;
        if ($namespace == 'ticket.client') {
            $ticketId = $id == substr(session_id(), -12) ? 0 : (int) $id;
            $allowedFileIds = static::getClientAttachmentReferences($ticketId,
                $draft ?: null);
        }
        $attrs[] = sprintf('data-draft-original="%s"',
            Format::viewableImages($original, [], true, $allowedFileIds));

        return array($draft ? $draft->getBodyWithImages(true, $allowedFileIds) : '',
            implode(' ', $attrs));
    }

    function getBodyWithImages($format, $allowedFileIds) {
        // Drafts can also quote existing thread images and preview unsaved uploads.
        return Format::viewableImages($this->getBody(), [
            'type' => 'D', 'object_id' => $this->getId(), 'allow_file_only' => true,
        ], $format, $allowedFileIds);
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

    private function prepareBody($body) {
        $client = strncasecmp($this->getNamespace(), 'ticket.client.', 14) === 0;
        // Change file.php urls back to content-id's
        $body = Format::sanitize($body, false,
            // Preserve annotation information, if any
            'img=data-annotations,data-orig-annotated-image-src', $client);
        if ($client && strpos($body, 'cid:') !== false) {
            $suffix = substr($this->getNamespace(), 14);
            $ticketId = $suffix == substr(session_id(), -12) ? 0 : (int) $suffix;
            list($body) = self::resolveClientImages($body, self::getClientAttachmentReferences(
                $ticketId, $this->getId() ? $this : null));
        }
        return $body ?: ' ';
    }

    function setBody($body) {
        $this->body = $this->prepareBody($body);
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
        if (isset($vars['body']) && strncasecmp($draft->getNamespace(), 'ticket.client.', 14) === 0)
            $draft->body = $draft->prepareBody($vars['body']);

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
