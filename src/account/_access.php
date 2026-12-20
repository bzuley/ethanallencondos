<?php
// The combined page: sign in on one half, request an account on the other.
function access_page($o = []) {
  $o += ['next' => '', 'email' => '', 'login_error' => '', 'req_error' => '', 'v' => ['name' => '', 'address' => '', 'email' => '', 'note' => ''], 'top' => ''];
  $v = $o['v'];
  page('Member portal sign in', $o['top'] . '
<div class="access">
<form id="signin" class="form-card" method="post" action="login.php">' . csrf_field() . '
  <h2>Sign in</h2>
  <p class="form-sub">For homeowners with an account.</p>
  ' . ($o['login_error'] ? msg(h($o['login_error']), 'error') : '') . '
  <input type="hidden" name="next" value="' . h($o['next']) . '">
  <label for="email">Email</label>
  <input id="email" name="email" type="email" autocomplete="username" required value="' . h($o['email']) . '">
  <label for="password">Password</label>
  <input id="password" name="password" type="password" autocomplete="current-password" required>
  <button class="btn" type="submit">Sign in</button>
  <p class="form-links"><a href="forgot.php">Forgot your password?</a></p>
</form>
<form id="request" class="form-card" method="post" action="request.php">' . csrf_field() . '
  <h2>Request an account</h2>
  <p class="form-sub">For owners of the 19 Ethan Allen Condominium homes. Each request is checked individually, and you’ll get an email once it’s approved.</p>
  ' . ($o['req_error'] ? msg(h($o['req_error']), 'error') : '') . '
  <label for="r-name">Full name</label>
  <input id="r-name" name="name" autocomplete="name" required maxlength="100" value="' . h($v['name']) . '">
  <label for="r-address">Home address</label>
  <input id="r-address" name="address" autocomplete="street-address" required maxlength="120" placeholder="e.g., 1003 Ethan Allen Ave., Unit B" value="' . h($v['address']) . '">
  <label for="r-email">Email</label>
  <input id="r-email" name="email" type="email" autocomplete="email" required value="' . h($v['email']) . '">
  <label for="r-note">Anything else? <span class="opt">(optional)</span></label>
  <textarea id="r-note" name="note" rows="2" maxlength="500" placeholder="For example, if you co-own your home with someone else">' . h($v['note']) . '</textarea>
  <div class="hp" aria-hidden="true"><label for="website">Leave this empty</label><input id="website" name="website" tabindex="-1" autocomplete="off"></div>
  <p class="hint">See what the site keeps about you on the <a href="privacy.php">privacy page</a>.</p>
  <button class="btn btn-alt" type="submit">Send request</button>
  <p class="form-note">Your name, address, and email are used only to manage your account. They aren’t shown to other members.</p>
</form>
</div>', 200, 'Sign in to see our community’s documents, finances, meetings, and the homeowner guide.', 'Member portal <em>sign in</em>');
}
