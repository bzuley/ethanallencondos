<?php
// Public page: what the site keeps about people, who can see it, and how long it is kept.
require __DIR__ . '/_lib.php';

$html = '<section class="admin-sec"><h2>What the site keeps</h2>
<ul>
<li><strong>Your account:</strong> your first name, home address, email, unit, when your account was made and when you last signed in. Your password is stored only in scrambled form, so nobody can read it.</li>
<li><strong>Sharing with neighbors:</strong> a phone number if you add one, and which of your first name, phone number and email you chose to share. Nothing is shared until you turn it on.</li>
<li><strong>Household records:</strong> the site administrator and EACA Board members keep names, contact details and notes for each home, such as accessibility needs and help given with the site. They may come from EACA records, email and the neighborhood group chat, and can include people without an account and past residents.</li>
<li><strong>Your choices:</strong> how you get ballots, the date you accepted the electronic ballot agreement, and which notifications you want.</li>
<li><strong>Notifications:</strong> for each device where you turn them on, the address the browser gives for sending notifications and a short description of the browser.</li>
<li><strong>Ballots:</strong> for each ballot returned, the owner’s name, unit, answers, the time and a receipt number. These also go into the ballot change log.</li>
<li><strong>Email voters:</strong> the name, unit and email of owners the EACA Board adds to vote by email, and the date each accepted the agreement.</li>
<li><strong>Homeowner recommendations:</strong> recommendations and comments show the poster’s first name and unit number to signed-in members, after an administrator approves them. Thumbs up and down show totals only.</li>
<li><strong>Owner Forum:</strong> posts and comments show the poster’s first name and unit number, like “Ethan 1114B,” to signed-in members. Posts and comments from before December 21, 2026 stay anonymous. Thumbs up and down show totals only, and the votes are stored under coded identifiers, not names. Household support shows only how many homes gave a thumbs up. On a special meeting request, you are asked before your thumbs up counts you as willing. Once 4 homes are willing, they see each other’s first names and unit numbers. Photos and PDFs attached to an issue can be opened by signed-in members, and photos are redrawn to remove location details. If you ignore an issue, that is stored the same way.</li>
<li><strong>Committees:</strong> each committee’s name, purpose and members, its messages with the writer’s name and time, and its documents with who added them.</li>
<li><strong>Documents added to the library:</strong> the file, who added it and when.</li>
<li><strong>Surveys:</strong> your answers, kept without your name. A separate coded list records that you answered, so you can answer only once.</li>
<li><strong>Corrections:</strong> what you write, the page, your name and email, and any screenshot you attach.</li>
<li><strong>Sign-in protection:</strong> coded records of recent sign-in attempts, used to block repeated guessing. They are cleared after a day.</li>
</ul></section>

<section class="admin-sec"><h2>Who can see it</h2>
<ul>
<li><strong>The site administrator</strong> can see account information, all household records and notes, ballot records, the email voter list and corrections.</li>
<li><strong>EACA Board members</strong> can see ballot records, the email voter list, the ballot change log, every committee’s messages and documents, and survey results, which have no names.</li>
<li><strong>EACA Board members</strong> can see and add to all household records and notes, including details a member has not shared with neighbors.</li>
<li><strong>Committee members</strong> can see their committee’s messages and documents. Every signed-in member can see each committee’s name, purpose and members.</li>
<li><strong>Other members</strong> see your first name and unit number on your posts, comments and committees, plus whatever you choose to share on the Neighbors page. They can’t see the rest of your information or the household records. Ballot results show totals, not names.</li>
<li><strong>Owners</strong> may ask to inspect ballot records, because they are EACA records. · 27A V.S.A. § 3-118</li>
</ul></section>

<section class="admin-sec"><h2>Where it is kept</h2>
<p>On the site’s web host, in a folder outside the public part of the website. Emails from the site are sent through the same host. Approved library documents, with the name of who added them, are kept with the site’s files in a private GitHub repository.</p>
<p>The site has no ads, no tracking and no analytics, and it doesn’t load anything from other websites. It doesn’t sell or share your information.</p>
<p>The site sets one cookie, to keep you signed in for up to 30 days.</p>
</section>

<section class="admin-sec"><h2>How long it is kept</h2>
<ul>
<li>Account information is kept until your account is removed. Removing it deletes your account information and turns off notifications on your devices. If you move out, the administrator may keep your name and contact details in the home’s history. Ballot records and corrections you sent stay.</li>
<li>Household records are kept until the administrator deletes them. Ask, and yours will be deleted.</li>
<li>Ballot records are kept for at least one year after the vote. · 27A V.S.A. § 3-118</li>
<li>The ballot change log is kept, so past votes can be checked.</li>
<li>Committee messages and documents are kept until the person who added them or an EACA Board member removes them, or the committee is removed.</li>
<li>Surveys and their answers are kept until an EACA Board member deletes the survey.</li>
<li>Documents added to the library are kept until an administrator removes them. Approved ones are also kept with the site’s files on GitHub, which keeps past versions.</li>
<li>Corrections are kept until the site administrator deletes them. You can ask for yours to be deleted.</li>
</ul>
<p>To see your information, correct it, or have your account removed, email <a href="mailto:' . h(ADMIN_EMAIL) . '">' . h(ADMIN_EMAIL) . '</a>.</p>
</section>';

page('Privacy', $html, 200, 'What this site keeps about you, who can see it, and how long it is kept.');
