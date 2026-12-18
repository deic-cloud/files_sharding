<?php
/** @var array $_ */
$r = $_['request'];
$v = $_['values'];
?>
<div class="guest-box fsh-access">
<?php if ($r === null): ?>
	<h2>Link expired</h2>
	<p>This link is no longer valid. Log in again to get a new one.</p>
<?php elseif ($r['state'] === 'approved'): ?>
	<h2>Access approved</h2>
	<p>Your access has been approved. <a href="<?php p(\OCP\Server::get(\OCP\IURLGenerator::class)->getAbsoluteURL('/')); ?>">Log in</a>.</p>
<?php elseif ($r['state'] === 'declined'): ?>
	<h2>Access not approved</h2>
	<p>Your request for access to <?php p($_['service']); ?> was not approved. If you work with someone here, they can invite you to a group, which gives you access.</p>
<?php elseif ($r['submitted'] > 0 && $_['error'] === ''): ?>
	<h2>Request sent</h2>
	<p>Thank you. Your request has been sent, and you will get an e-mail at <strong><?php p($r['email']); ?></strong> when it has been handled.</p>
	<p>Account: <code><?php p($r['uid']); ?></code></p>
<?php else: ?>
	<h2>Access on request</h2>
	<p><?php p($_['service']); ?> is open to people at the institutions it serves and their collaborators. Your institution is not among them, so your account (<code><?php p($r['uid']); ?></code>) is not active yet.</p>
	<p>Tell us why you need access, and we will look at your request.</p>
	<?php if ($_['error'] !== ''): ?><p class="fsh-access-error"><?php p($_['error']); ?></p><?php endif; ?>
	<form method="post">
		<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
		<input type="hidden" name="t" value="<?php p($_['token']); ?>">
		<label for="fsh-reason">Why do you need access?</label>
		<textarea id="fsh-reason" name="reason" rows="5" maxlength="3000" required><?php p($v['reason']); ?></textarea>
		<label for="fsh-contact">Your collaborator or project here (name, institution)</label>
		<input id="fsh-contact" type="text" name="contact" maxlength="500" required value="<?php p($v['contact']); ?>">
		<label for="fsh-email">Your e-mail address, for the answer</label>
		<input id="fsh-email" type="email" name="email" maxlength="200" required value="<?php p($v['email']); ?>">
		<button type="submit" class="primary">Send request</button>
	</form>
<?php endif; ?>
</div>
<style>
.fsh-access { text-align: left; max-width: 34em; }
.fsh-access h2 { margin-bottom: .6em; }
.fsh-access p { margin: .5em 0; }
.fsh-access form { display: flex; flex-direction: column; gap: .3em; margin-top: 1em; }
.fsh-access label { font-weight: bold; margin-top: .6em; }
.fsh-access textarea, .fsh-access input[type=text], .fsh-access input[type=email] { width: 100%; box-sizing: border-box; }
.fsh-access button { margin-top: 1em; align-self: flex-start; }
.fsh-access .fsh-access-error { color: var(--color-error-text, #8A0000); font-weight: bold; }
</style>
