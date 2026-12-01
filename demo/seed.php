<?php

/**
 * @file
 * Seeds the MCP Gateway demo site: roles, users, content and tokens.
 *
 * Run with: vendor/bin/drush php:script seed/seed.php
 */

use Drupal\node\Entity\Node;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;

$read_tools = ['site_info', 'list_content_types', 'search_content', 'get_node', 'list_changes'];
$write_tools = ['create_draft', 'update_node', 'undo_change'];

// Roles.
$roles = [
  'ai_editor' => [
    'label' => 'AI assisted editor',
    'perms' => array_merge(
      ['use mcp gateway', 'access content', 'view own unpublished content',
        'create article content', 'edit own article content',
        'create page content', 'edit own page content',
        'view article revisions', 'revert article revisions', 'delete own article content',
        'access content overview', 'access navigation', 'view the administration theme',
      ],
      array_map(fn($t) => "use mcp tool $t", array_merge($read_tools, $write_tools)),
    ),
  ],
  'ai_reviewer' => [
    'label' => 'AI read only reviewer',
    'perms' => array_merge(
      ['use mcp gateway', 'access content'],
      array_map(fn($t) => "use mcp tool $t", $read_tools),
    ),
  ],
];
foreach ($roles as $id => $info) {
  $role = Role::load($id) ?? Role::create(['id' => $id, 'label' => $info['label']]);
  foreach ($info['perms'] as $perm) {
    $role->grantPermission($perm);
  }
  $role->save();
}
// Admins can see the audit log too.
Role::load('administrator')?->save();

// Users.
$users = [];
foreach ([
  'maria' => ['ai_editor', 'maria@example.com'],
  'sam' => ['ai_reviewer', 'sam@example.com'],
  'dana' => ['content_editor', 'dana@example.com'],
] as $name => [$role, $mail]) {
  $existing = user_load_by_name($name);
  $account = $existing ?: User::create(['name' => $name, 'mail' => $mail, 'status' => 1]);
  // maria and sam have public demo passwords (shown on the front page); dana
  // is a human editor nobody logs in as.
  $account->setPassword($name === 'dana' ? bin2hex(random_bytes(12)) : $name . '-demo');
  $account->addRole($role);
  $account->save();
  $users[$name] = $account;
}

// Content. Owned by dana (a human editor), so maria's AI drafts stand apart.
$articles = [
  [
    'Naloxone: what it is and where to get it',
    'Naloxone is a medicine that can rapidly reverse an opioid overdose. It is available as a nasal spray and as an injection, and in the United States the nasal spray can be bought over the counter at most pharmacies. Our outreach team keeps free kits at every community center listed on the Locations page. If you think someone is overdosing, call 911, give naloxone, and stay with the person until help arrives.',
    ['overdose', 'naloxone', 'harm reduction'],
  ],
  [
    'Finding mental health support in your county',
    'If you or someone you know is struggling, help is available. You can call or text 988 to reach the 988 Suicide and Crisis Lifeline at any time. For ongoing care, our directory lists county clinics that offer sliding scale fees, telehealth appointments and walk in hours. Most clinics do not require a referral for a first visit.',
    ['mental health', '988', 'clinics'],
  ],
  [
    'Spring 2027 community grant program now open',
    'The Community Health Resource Hub is accepting applications for small grants of up to 25,000 dollars for local organizations running prevention, peer support or recovery programs. Applications close on March 31. Priority goes to programs serving rural counties and to organizations that have not received a grant from us before. Read the eligibility guide before you apply.',
    ['grants', 'funding'],
  ],
  [
    'Grant eligibility guide',
    'Eligible applicants are nonprofit organizations, tribal organizations and local public agencies. Programs must operate within the service area and must report outcomes twice a year. Funds may pay for staff time, training, supplies and outreach materials. Funds may not pay for construction, lobbying or debt.',
    ['grants', 'eligibility'],
  ],
  [
    'Volunteer peer support training',
    'Our eight week peer support training prepares volunteers with lived experience of recovery to support others. Sessions cover active listening, crisis response basics, boundaries, and connecting people to clinical care. Classes meet Tuesday evenings and are offered in person and online.',
    ['peer support', 'training', 'volunteers'],
  ],
  [
    'Youth prevention toolkit for schools',
    'The toolkit gives middle and high school staff ready to use lessons on stress, substance use and asking for help. Each lesson runs about 30 minutes and includes a facilitator guide, a short video and a take home sheet for families. Schools can request printed copies at no cost.',
    ['youth', 'prevention', 'schools'],
  ],
];
$created = [];
foreach ($articles as [$title, $body, $tags]) {
  $node = Node::create([
    'type' => 'article',
    'title' => $title,
    'body' => ['value' => "<p>$body</p>", 'format' => 'basic_html', 'summary' => ''],
    'uid' => $users['dana']->id(),
    'status' => 1,
    'revision_log' => 'Initial version by the content team.',
  ]);
  $node->save();
  $created[] = $node;
}

// An unpublished internal note: proves the AI cannot see what its user cannot.
Node::create([
  'type' => 'article',
  'title' => 'INTERNAL: draft budget figures for the board',
  'body' => ['value' => '<p>Confidential draft. Not for AI tools or the public.</p>', 'format' => 'basic_html'],
  'uid' => $users['dana']->id(),
  'status' => 0,
])->save();

// Basic pages.
Node::create([
  'type' => 'page',
  'title' => 'About this demo',
  'body' => ['value' => file_get_contents(__DIR__ . '/about.html'), 'format' => 'full_html'],
  'uid' => 1,
  'status' => 1,
  'path' => ['alias' => '/about-demo'],
])->save();

// Front page shows the about page.
\Drupal::configFactory()->getEditable('system.site')
  ->set('page.front', '/about-demo')
  ->set('slogan', 'A demo of MCP Gateway: AI assistants that follow Drupal permissions')
  ->save();

// Personal tokens for the two demo users.
$tokens = \Drupal::service('Drupal\mcp_gateway\TokenRepository');
$out = [];
foreach (['maria', 'sam'] as $name) {
  $out[$name] = $tokens->generate((int) $users[$name]->id(), 'Demo token');
}
// The demo console (mcp_demo module) uses these to call /mcp without a login.
\Drupal::state()->set('mcp_demo.tokens', $out);
$token_file = getenv('TOKEN_FILE') ?: sys_get_temp_dir() . '/mcp_demo_tokens.json';
file_put_contents($token_file, json_encode($out, JSON_PRETTY_PRINT));
echo "Seeded " . count($created) . " articles, 2 pages, 3 users. Tokens written.\n";
