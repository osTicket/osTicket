<div id="quick-notes">
<?php
$can_edit_notes = $thisstaff->hasPerm($create_note_perm);
foreach ($notes as $note) {
    $show_options = $can_edit_notes && ($thisstaff->isAdmin()
        || $note->staff_id == $thisstaff->getId());
    include STAFFINC_DIR."templates/note.tmpl.php";
} ?>
</div>
<?php if ($can_edit_notes) { ?>
<div id="new-note-box">
<div class="quicknote" id="new-note" data-url="<?php echo $create_note_url; ?>">
<div class="body">
    <a href="#"><i class="icon-plus icon-large"></i> &nbsp;
    <?php echo __('Click to create a new note'); ?></a>
</div>
</div>
</div>
<?php } ?>
