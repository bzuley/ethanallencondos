<?php
// The combined page: sign in on one half, request an account on the other.
function access_page($o = []) {
  $o += ['next' => '', 'email' => '', 'login_error' => '', 'req_error' => '', 'v' => ['name' => '', 'unit' => '', 'email' => ''], 'top' => ''];
  $v = $o['v'];
  page('Member portal sign in', $o['top'] . '
<div class="access">
<form id="signin" class="form-card" method="post" action="login">' . csrf_field() . '
  <h2>Sign in</h2>
  <p class="form-sub">For homeowners with an account.</p>
  ' . ($o['login_error'] ? msg(h($o['login_error']), 'error') : '') . '
  <input type="hidden" name="next" value="' . h($o['next']) . '">
  <label for="email">Username</label>
  <input id="email" name="email" type="text" autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="200" required value="' . h($o['email']) . '">
  <label for="password">Password</label>
  <input id="password" name="password" type="password" autocomplete="current-password" required>
  <button class="btn" type="submit">Sign in</button>
  <details class="form-links"><summary>Forgot your username?</summary><p class="hint">It’s your first name plus your home number and letter, like Ethan1114B. Your email address works too.</p></details>
  <p class="form-links"><a href="forgot">Forgot your password?</a></p>
</form>
<form id="request" class="form-card" method="post" action="request">' . csrf_field() . '
  <h2>Request an account</h2>
  <p class="form-sub">For owners of the 19 Ethan Allen Condominium homes. Each request is checked individually, and you’ll get an email once it’s approved.</p>
  ' . ($o['req_error'] ? msg(h($o['req_error']), 'error') : '') . '
  <label for="r-name">First name</label>
  <input id="r-name" name="name" autocomplete="given-name" required maxlength="40" value="' . h($v['name']) . '">
  <label for="r-address">Home address</label>
  <select id="r-address" name="unit" required>' . unit_options($v['unit'] ?? '') . '</select>
  <label for="r-email">Email</label>
  <input id="r-email" name="email" type="email" autocomplete="email" required value="' . h($v['email']) . '">
  <div class="hp" aria-hidden="true"><label for="website">Leave this empty</label><input id="website" name="website" tabindex="-1" autocomplete="off"></div>
  <p class="hint">See what the site keeps about you on the <a href="privacy">privacy page</a>.</p>
  <button class="btn btn-alt" type="submit">Send request</button>
  <p class="form-note">Your first name, home and email are used to manage your account. Other members see your first name and home number, like “Ethan 1114B,” on your posts and comments and on any committee you serve on. They don’t see your email.</p>
</form>
</div>', 200, 'Sign in to see our community’s documents, finances, meetings, and the homeowner guide.', 'Member portal <em>sign in</em>');
}
