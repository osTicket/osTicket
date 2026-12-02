<?php if ($content) {
    $imageOptions = $content->getInlineImageOptions();
    list($title, $body) = $ost->replaceTemplateVariables(
        array($content->getName(), $content->getBody())); ?>
<h1><?php echo Format::display($title, true, true, $imageOptions); ?></h1>
<p><?php
echo Format::display($body, true, true, $imageOptions); ?>
</p>
<?php } else { ?>
<h1><?php echo __('Account Registration'); ?></h1>
<p>
<strong><?php echo __('Thanks for registering for an account.'); ?></strong>
</p>
<p><?php echo __(
"We've just sent you an email to the address you entered. Please follow the link in the email to confirm your account and gain access to your tickets."
); ?>
</p>
<?php } ?>
