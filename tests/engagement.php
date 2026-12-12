<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use MauticPlugin\IntellectItMcpBundle\Service\EngagementReport;
use Mcp\Exception\ToolCallException;

require $argv[1].'/vendor/autoload.php';
require_once __DIR__.'/../Service/McpError.php';
require_once __DIR__.'/../Service/EngagementReport.php';

define('MAUTIC_TABLE_PREFIX', null);
$db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
foreach ([
    'CREATE TABLE leads (id INTEGER PRIMARY KEY, industry TEXT)',
    "INSERT INTO leads VALUES (1,'IT'), (2,NULL), (3,'IT')",
    'CREATE TABLE lead_fields (object,alias,is_published)',
    "INSERT INTO lead_fields VALUES ('lead','industry',1)",
    'CREATE TABLE lead_lists_leads (lead_id INTEGER,leadlist_id INTEGER,manually_removed INTEGER)',
    'INSERT INTO lead_lists_leads VALUES (1,2,0),(2,2,1),(3,2,0),(4,2,0)',
    "INSERT INTO leads VALUES (4,'IT')",
    'CREATE TABLE companies (id INTEGER,companyindustry TEXT)',
    "INSERT INTO companies VALUES (8,'Tech'),(9,'Tech')",
    "INSERT INTO lead_fields VALUES ('company','companyindustry',1)",
    'CREATE TABLE companies_leads (lead_id INTEGER,company_id INTEGER)',
    'INSERT INTO companies_leads VALUES (1,8),(1,9),(2,8)',
    'CREATE TABLE campaign_events (id INTEGER,campaign_id INTEGER)',
    'INSERT INTO campaign_events VALUES (12,4)',
    'CREATE TABLE email_stats (id INTEGER PRIMARY KEY,email_id INTEGER,lead_id INTEGER,date_sent TEXT,date_read TEXT,is_failed INTEGER,source TEXT,source_id INTEGER)',
    "INSERT INTO email_stats VALUES
        (1,10,1,'2026-01-01 10:00:00','2026-01-01 11:00:00',0,'campaign.event',12),
        (2,10,1,'2026-01-03 10:00:00',NULL,0,NULL,NULL),
        (3,11,2,'2026-01-02 10:00:00',NULL,0,NULL,NULL),
        (4,11,3,'2026-01-02 11:00:00',NULL,1,NULL,NULL),
        (5,11,1,'2026-01-02 10:00:00','2026-02-01 01:00:00',0,NULL,NULL),
        (6,11,3,'2026-01-02 12:00:00',NULL,0,NULL,NULL)",
    'ALTER TABLE email_stats ADD COLUMN list_id INTEGER',
    'CREATE TABLE page_redirects (id INTEGER PRIMARY KEY,url TEXT)',
    "INSERT INTO page_redirects VALUES (1,'https://example.com/a?q=secret'),(2,'https://example.com/b')",
    'CREATE TABLE lead_donotcontact (lead_id INTEGER,channel TEXT,reason INTEGER)',
    "INSERT INTO lead_donotcontact VALUES (1,'email',1),(2,'email',2)",
    'CREATE TABLE page_hits (id INTEGER PRIMARY KEY,source TEXT,source_id INTEGER,lead_id INTEGER,redirect_id INTEGER,page_id INTEGER,date_hit TEXT,url TEXT)',
    "INSERT INTO page_hits VALUES
        (1,'email',10,1,1,NULL,'2026-01-01 12:00:00','https://example.com/a?q=secret'),
        (2,'email',10,1,1,NULL,'2026-01-01 13:00:00','https://example.com/a#anchor'),
        (3,'email',10,1,1,NULL,'2026-01-04 12:00:00','https://example.com/b'),
        (4,'email',11,2,2,NULL,'2026-01-03 12:00:00','https://example.com/b'),
        (5,'email',10,1,NULL,3,'2026-01-01 14:00:00','https://example.com/c'),
        (6,NULL,NULL,NULL,NULL,3,'2026-01-01 14:00:00',NULL)",
    'CREATE TABLE form_submissions (lead_id INTEGER,date_submitted TEXT)',
    "INSERT INTO form_submissions VALUES (1,'2026-01-01 15:00:00'),(1,'2026-01-01 16:00:00'),(2,'2026-01-22 00:00:00')",
] as $sql) {
    $db->executeStatement($sql);
}
$report = new EngagementReport($db);
$run = static fn (array $changes = []) => $report->run(...($changes + [
    'emails' => [10 => [], 11 => []], 'from' => '2026-01-01', 'until' => '2026-02-01',
    'observeFrom' => '', 'observeUntil' => '', 'group' => 'email', 'cohort' => 'all',
    'dimension' => '', 'value' => '', 'campaignId' => 0, 'link' => '', 'minimum' => 1,
    'offset' => 0, 'limit' => 20, 'timezone' => 'UTC', 'days' => 7,
]));
$r = $run();
$m = $r['summary'];
$family = $run(['group' => 'mailout', 'emails' => [10 => ['family' => 10], 11 => ['family' => 10]]]);
assert(1 === $family['total'] && 3 === $family['rows'][0]['recipients'] && 5 === $family['rows'][0]['sent']);
$attempts = $run(['group' => 'send']);
assert(6 === $attempts['total'] && 2 === $attempts['rows'][0]['key'] && 1 === $attempts['rows'][0]['contact_id']);
assert(1 === $run(['group' => 'contact', 'cohort' => 'current_unsubscribe'])['rows'][0]['key']);
assert(2 === $run(['group' => 'contact', 'cohort' => 'current_bounce'])['rows'][0]['key']);
assert(0 === $run(['from' => '2026-01-03', 'cohort' => 'inactive'])['summary']['recipients']);
assert(1 === $run(['from' => '2026-01-03', 'cohort' => 'uncertain'])['summary']['recipients']);
$quarter = $run(['group' => 'month', 'until' => '2026-04-01', 'comparePrevious' => true]);
assert('2025-10-01' === $quarter['previous']['from'] && '2025-12' === $quarter['rows'][2]['previous_key']);
$prior = $run(['group' => 'contact', 'from' => '2026-01-03', 'until' => '2026-01-05', 'comparePrevious' => true]);
assert(3 === $prior['total'] && 'ambiguous_clicks' === $prior['rows'][0]['trend'] && 'no_current_send' === $prior['rows'][1]['trend']);
assert(5 === $m['sent'] && 1 === $m['failed'] && 3 === $m['recipients']);
assert(3 === $m['clicks'] && 2 === $m['clickers'] && 1 === $m['openers']);
assert(66.67 === $m['ctr_pct'] && 100.0 === $m['click_to_open_pct'] && null === $m['bounce_pct']);
assert(1 === $r['ambiguous_clicks_before_filters'] && 3600 === $m['min_seconds_to_open']);
assert(0 === $run(['from' => '2026-01-03'])['summary']['clicks']);
assert(2 === $run(['observeUntil' => '2026-02-02'])['summary']['opened_sends']);
assert(1 === $run(['campaignId' => 4])['summary']['sent']);
assert(null === $run(['emails' => [99 => []]])['summary']['ctr_pct']);
assert(2 === $run(['group' => 'audience', 'dimension' => 'company.companyindustry', 'filterBy' => 'industry', 'value' => 'IT'])['total']);
assert(['Security'] === $run(['group' => 'company', 'emails' => [10 => ['topic' => 'Security']]])['rows'][0]['engaged_topics']);
assert(1 === $run(['group' => 'frequency', 'filterBy' => 'segment', 'value' => '2'])['summary']['no_retained_send_for_selected_emails']);
assert(2 === $run(['group' => 'audience', 'dimension' => 'industry', 'filterBy' => 'segment', 'value' => '2'])['rows'][0]['recipients']);
assert(1 === $run(['group' => 'conversion'])['summary']['submitters_without_sequence']);
assert(2 === $run(['group' => 'audience', 'dimension' => 'industry'])['total']);
$db->executeStatement("UPDATE leads SET industry='IT' WHERE id=2");
assert(1 === $run(['group' => 'audience', 'dimension' => 'industry'])['total']);
assert(2 === $run(['group' => 'company', 'cohort' => 'engaged', 'minimum' => 2])['rows'][0]['recipients']);
assert(3 === $run(['group' => 'contact', 'cohort' => 'inactive'])['rows'][0]['key']);
assert(2 === $run(['group' => 'contact', 'cohort' => 'clicked', 'limit' => 1, 'offset' => 1])['rows'][0]['key']);
assert('https://example.com/a' === $run(['group' => 'url'])['rows'][0]['key']);
assert(3 === $run(['group' => 'domain'])['rows'][0]['clicks']);
assert(1 === $run(['group' => 'conversion'])['summary']['converters']);
assert(2 === $run(['group' => 'frequency'])['total']);
assert(2 === $run(['group' => 'frequency'])['summary']['currently_suppressed']);
$db->executeStatement('DELETE FROM lead_donotcontact WHERE lead_id=1');
assert(0 === $run(['cohort' => 'current_unsubscribe'])['summary']['sent']);
assert(0 === $run(['group' => 'frequency'])['summary']['current_unsubscribe']);
assert(12 === $run(['group' => 'step', 'campaignId' => 4])['rows'][0]['key']);
assert(2 === $run(['group' => 'contact', 'from' => '2026-01-03', 'until' => '2026-01-05', 'comparePrevious' => true])['rows'][0]['previous_clicks']);
assert(31 === $run(['group' => 'day'])['total']);
assert(['2026-10-03 14:00:00', '2026-10-04 13:00:00'] === $run(['from' => '2026-10-04', 'until' => '2026-10-05', 'timezone' => 'Australia/Melbourne'])['send_utc']);
assert(2 === $run(['group' => 'contact', 'cohort' => 'clicked', 'link' => 'https://example.com/a'])['rows'][0]['clicks']);
assert(1 === $run(['group' => 'contact', 'minimum' => 2])['total']);
assert(0 === $run(['group' => 'url', 'observeFrom' => '2026-01-05'])['total']);
assert(0 === $run(['group' => 'conversion', 'emails' => [99 => []]])['summary']['converters']);
assert(2 === $run(['group' => 'week', 'until' => '2026-01-06'])['total']);
assert(0 === $run(['group' => 'month', 'until' => '2026-03-01'])['rows'][1]['sent']);
assert(1 === $run(['group' => 'contact', 'limit' => 1])['nextOffset']);
assert([] === $run(['group' => 'contact', 'offset' => 3])['rows']);
foreach ([['dimension' => 'id;delete'], ['dimension' => 'id'], ['group' => 'step'], ['filterBy' => 'segment', 'value' => '2x'], ['until' => '2026-02-30'], ['limit' => 101], ['cohort' => 'bounced']] as $invalid) {
    try {
        $run($invalid);
        throw new RuntimeException('Accepted invalid report');
    } catch (ToolCallException) {
    }
}
// Quarterly customer/prospect comparison, then article -> account -> person drill-down.
$db->executeStatement('ALTER TABLE leads ADD COLUMN customer_type TEXT');
$db->executeStatement("INSERT INTO lead_fields VALUES ('lead','customer_type',1)");
$db->executeStatement("UPDATE leads SET customer_type=CASE WHEN id=2 THEN 'prospect' ELSE 'customer' END");
$db->executeStatement("INSERT INTO email_stats VALUES (7,11,3,'2025-11-01 10:00:00','2025-11-01 11:00:00',0,NULL,NULL,NULL)");
$quarter = ['until' => '2026-04-01', 'comparePrevious' => true];
$audiences = array_column($run($quarter + ['group' => 'audience', 'dimension' => 'customer_type'])['rows'], null, 'key');
assert(2 === $audiences['customer']['recipients'] && 1 === $audiences['customer']['previous_openers']);
assert(100.0 === $audiences['prospect']['ctr_pct'] && 50.0 === $audiences['customer']['ctr_pct']);
$prospects = ['filterBy' => 'customer_type', 'value' => 'prospect', 'until' => '2026-04-01'];
$article = $run($prospects + ['group' => 'url'])['rows'][0];
assert('https://example.com/b' === $article['key'] && 1 === $article['clickers']);
$account = $run($prospects + ['group' => 'company', 'link' => $article['key'], 'cohort' => 'clicked'])['rows'][0];
assert(8 === $account['key']);
$people = $run(['group' => 'contact', 'filterBy' => 'company', 'value' => (string) $account['key'], 'link' => $article['key'], 'cohort' => 'clicked']);
assert([2] === array_column($people['rows'], 'key'));
$trends = array_column($run($quarter + ['group' => 'contact'])['rows'], 'trend', 'key');
assert('stopped_engaging' === $trends[3]);
$db->executeStatement("UPDATE page_redirects SET url='https://example.com/email/unsubscribe/token' WHERE id=2");
$operational = $run(['group' => 'url'])['rows'][1];
assert($operational['possible_operational_link'] && 'https://example.com/email/unsubscribe' === $operational['key']);
$db->executeStatement("INSERT INTO page_hits VALUES (7,'email',10,1,1,NULL,'2026-01-01 16:01:00','https://example.com/a')");
assert(0 === $run(['group' => 'conversion'])['summary']['converters']);
foreach (['email','mailout','send','company','contact','audience','step','send_list','url','domain','day','week','month','frequency','conversion'] as $group) {
    $empty = $run(['emails' => [99 => []], 'group' => $group, 'campaignId' => 4, 'dimension' => 'industry']);
    assert(0 === $empty['summary']['recipients'] && null === $empty['summary']['ctr_pct']);
}
$db->executeStatement("WITH RECURSIVE ids(n) AS (SELECT 10 UNION ALL SELECT n+1 FROM ids WHERE n<5009) INSERT INTO leads (id) SELECT n FROM ids");
$db->executeStatement("INSERT INTO email_stats SELECT id,10,id,'2026-01-01 12:00:00',NULL,0,NULL,NULL,NULL FROM leads WHERE id>=10");
assert(5003 === $run(['group' => 'contact'])['total']);
$db->executeStatement("WITH RECURSIVE ids(n) AS (SELECT 5010 UNION ALL SELECT n+1 FROM ids WHERE n<20010) INSERT INTO leads (id) SELECT n FROM ids");
$db->executeStatement("INSERT INTO email_stats SELECT id,10,id,'2026-01-01 12:00:00',NULL,0,NULL,NULL,NULL FROM leads WHERE id>=5010");
try {
    $run();
    throw new RuntimeException('Returned a partial result above the row limit');
} catch (ToolCallException $e) {
    assert(str_contains($e->getMessage(), '20000'));
}
echo "Engagement checks passed\n";
