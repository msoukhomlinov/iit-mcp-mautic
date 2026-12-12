<?php

declare(strict_types=1);

namespace MauticPlugin\IntellectItMcpBundle\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

final class EngagementReport
{
    private const MAX_ROWS = 20000;

    public function __construct(private Connection $db)
    {
    }

    private function rows(string $sql, array $params): array
    {
        $types = [];
        foreach ($params as $key => $value) {
            if (is_array($value)) {
                $types[$key] = ArrayParameterType::INTEGER;
            }
        }
        $rows = $this->db->fetchAllAssociative($sql.' LIMIT '.(self::MAX_ROWS + 1), $params, $types);
        if (count($rows) > self::MAX_ROWS) {
            throw McpError::from('Report exceeds 20000 records. Narrow the date range or email selection.');
        }

        return $rows;
    }

    private static function rate(int $n, int $d): ?float
    {
        return $d ? round(100 * $n / $d, 2) : null;
    }

    private static function metrics(array $sends): array
    {
        $sent = $failed = $opened = $clicks = 0;
        $contacts = $openers = $clickers = $emails = [];
        $first = $last = $lastOpen = $lastClick = $openDelay = $clickDelay = null;
        foreach ($sends as $s) {
            if ($s['is_failed']) {
                ++$failed;
                continue;
            }
            ++$sent;
            $id = $s['lead_id'];
            $contacts[$id] = $emails[$s['email_id']] = true;
            $first = min($first ?? $s['date_sent'], $s['date_sent']);
            $last = max($last, $s['date_sent']);
            if ($s['opened']) {
                ++$opened;
                $openers[$id] = true;
                $lastOpen = max($lastOpen, $s['opened']);
                $delay = strtotime($s['opened'].' UTC') - strtotime($s['date_sent'].' UTC');
                $openDelay = min($openDelay ?? $delay, $delay);
            }
            foreach ($s['hits'] as $hit) {
                ++$clicks;
                $clickers[$id] = true;
                $lastClick = max($lastClick, $hit['date_hit']);
                $delay = strtotime($hit['date_hit'].' UTC') - strtotime($s['date_sent'].' UTC');
                $clickDelay = min($clickDelay ?? $delay, $delay);
            }
        }
        $engaged = $clickers + $openers;
        $both = count(array_intersect_key($clickers, $openers));

        return [
            'sent' => $sent, 'failed' => $failed, 'recipients' => count($contacts), 'distinct_emails' => count($emails),
            'engaged' => count($engaged), 'inactive' => count($contacts) - count($engaged),
            'opened_sends' => $opened, 'openers' => count($openers), 'clicks' => $clicks, 'clickers' => count($clickers),
            'open_pct' => self::rate(count($openers), count($contacts)), 'ctr_pct' => self::rate(count($clickers), count($contacts)),
            'click_to_open_pct' => self::rate($both, count($openers)),
            'first_sent' => $first, 'last_sent' => $last, 'latest_first_open' => $lastOpen, 'last_click' => $lastClick,
            'min_seconds_to_open' => $openDelay, 'min_seconds_to_click' => $clickDelay,
            'queued' => null, 'confirmed_delivery' => null,
            'bounced' => null, 'unsubscribed' => null, 'bounce_pct' => null, 'unsubscribe_pct' => null,
        ];
    }

    public function run(array $emails, string $from, string $until, string $observeFrom, string $observeUntil,
        string $group, string $cohort, string $dimension, string $value, int $campaignId, string $link,
        int $minimum, int $offset, int $limit, string $timezone, int $days, bool $comparePrevious = false, string $filterBy = '', bool $internal = false): array
    {
        $p = defined('MAUTIC_TABLE_PREFIX') ? (string) MAUTIC_TABLE_PREFIX : '';
        if (!$emails || count($emails) > 50 || $limit < 1 || $limit > 100 || $offset < 0 || $minimum < 1 || $days < 1 || $days > 90) {
            throw McpError::from('Use 1–50 emails, limit 1–100, nonnegative offset, positive minimum and 1–90 conversion days.');
        }
        if (!in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            throw McpError::from('Use an IANA time zone.');
        }
        $zone = new \DateTimeZone($timezone);
        $utc = new \DateTimeZone('UTC');
        $dates = [];
        foreach ([$from, $until, $observeFrom ?: $from, $observeUntil ?: $until] as $date) {
            if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $date)) {
                throw McpError::from('Expected YYYY-MM-DD.');
            }
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, $zone);
            if (!$d || $d->format('Y-m-d') !== $date) {
                throw McpError::from('Expected YYYY-MM-DD.');
            }
            $dates[] = $d->setTimezone($utc)->format('Y-m-d H:i:s');
        }
        [$start, $end, $a, $b] = $dates;
        if ($start >= $end || $a >= $b || $start >= $b || strtotime($b.' UTC') - strtotime(min($start, $a).' UTC') > 732 * 86400 || strtotime($end.' UTC') - strtotime($start.' UTC') > 732 * 86400) {
            throw McpError::from('Use increasing windows within two years with observations after send start.');
        }
        if (!in_array($group, ['step', 'send_list', 'email', 'audience', 'contact', 'company', 'url', 'domain', 'day', 'week', 'month', 'frequency', 'conversion'], true)
            || !in_array($cohort, ['all', 'sent', 'opened', 'clicked', 'engaged', 'inactive'], true)) {
            throw McpError::from('Unknown grouping or cohort. Historical bounces and unsubscribes are unavailable.');
        }
        if (('audience' === $group && '' === $dimension) || ('' !== $filterBy && '' === $value)
            || ('' !== $value && '' === $filterBy && '' === $dimension)) {
            throw McpError::from('Specify the audience dimension and pair filterBy with a value.');
        }
        $filterBy = '' === $value ? '' : ($filterBy ?: $dimension);
        if (in_array($filterBy, ['segment', 'company', 'tag'], true) && !preg_match('/^[1-9][0-9]{0,9}$/D', $value)) {
            throw McpError::from('Membership filters require a positive ID.');
        }
        $previous = null;
        if ($comparePrevious) {
            if ($observeFrom || $observeUntil || !in_array($group, ['email', 'company', 'contact', 'audience', 'frequency'], true)) {
                throw McpError::from('Previous comparison uses default observations and email, company, contact, audience or frequency groups.');
            }
            $begin = new \DateTimeImmutable($from, $zone);
            $prior = $begin->modify('-'.$begin->diff(new \DateTimeImmutable($until, $zone))->days.' days')->format('Y-m-d');
            $previous = $this->run($emails, $prior, $from, '', '', $group, $cohort, $dimension, $value,
                $campaignId, $link, 1, 0, 100, $timezone, $days, false, $filterBy, true);
        }
        if ('step' === $group && !$campaignId) {
            throw McpError::from('Step grouping requires an authorised campaignId.');
        }
        $params = ['ids' => array_keys($emails), 'start' => $start, 'end' => $end];
        $where = 's.email_id IN (:ids) AND s.date_sent >= :start AND s.date_sent < :end';
        if ($campaignId) {
            $where .= " AND s.source='campaign.event' AND s.source_id IN (SELECT id FROM {$p}campaign_events WHERE campaign_id=:campaign)";
            $params['campaign'] = $campaignId;
        }
        $sends = [];
        foreach ($this->rows("SELECT s.id,s.email_id,s.lead_id,s.list_id,s.source_id,s.date_sent,s.date_read,s.is_failed
            FROM {$p}email_stats s JOIN {$p}leads l ON l.id=s.lead_id WHERE $where", $params) as $s) {
            $read = $s['date_read'];
            $s['opened'] = !$s['is_failed'] && $read >= max($a, $s['date_sent']) && $read < $b ? $read : null;
            $s['hits'] = [];
            $sends[$s['id']] = $s;
        }

        // Check competing sends outside the requested cohort too.
        $hits = $this->rows("SELECT h.id,h.date_hit,r.url,s.id AS stat_id,
            EXISTS (SELECT 1 FROM {$p}email_stats other_s WHERE other_s.email_id=s.email_id
                AND other_s.lead_id=s.lead_id AND other_s.id<>s.id AND other_s.is_failed=0
                AND other_s.date_sent<=h.date_hit) AS ambiguous
            FROM {$p}email_stats s JOIN {$p}page_hits h ON h.source='email' AND h.source_id=s.email_id
                AND h.lead_id=s.lead_id AND h.redirect_id IS NOT NULL AND h.date_hit>=s.date_sent
            JOIN {$p}page_redirects r ON r.id=h.redirect_id
            WHERE $where AND s.is_failed=0 AND h.date_hit>=:a AND h.date_hit<:b", $params + compact('a', 'b'));
        $excluded = [];
        foreach ($hits as $h) {
            if (!isset($sends[$h['stat_id']])) {
                continue;
            }
            if ($h['ambiguous']) {
                $excluded[$h['id']] = true;
                continue;
            }
            $parts = parse_url((string) $h['url']);
            $url = isset($parts['host'], $parts['scheme']) && in_array($parts['scheme'], ['https', 'http'], true)
                ? $parts['scheme'].'://'.strtolower($parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '').($parts['path'] ?? '')
                : '';
            if ('' === $link || $link === $url) {
                $sends[$h['stat_id']]['hits'][] = ['date_hit' => $h['date_hit'], 'url' => $url];
            }
        }

        unset($hits);
        $ids = array_values(array_unique(array_column($sends, 'lead_id')));
        $attributes = [];
        foreach (array_unique([$dimension, $filterBy, 'company' === $group ? 'company' : '']) as $field) {
            if ('' === $field) {
                continue;
            }
            $sql = match ($field) {
                'company' => "SELECT lead_id,company_id AS attr FROM {$p}companies_leads WHERE lead_id IN (:ids)",
                'segment' => "SELECT lead_id,leadlist_id AS attr FROM {$p}lead_lists_leads WHERE manually_removed=0 AND lead_id IN (:ids)",
                'tag' => "SELECT lead_id,tag_id AS attr FROM {$p}lead_tags_xref WHERE lead_id IN (:ids)",
                default => null,
            };
            if (null === $sql) {
                $company = str_starts_with($field, 'company.');
                $alias = $company ? substr($field, 8) : $field;
                if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $alias)
                    || !$this->db->fetchOne("SELECT 1 FROM {$p}lead_fields WHERE object=? AND is_published=1 AND alias=?", [$company ? 'company' : 'lead', $alias])) {
                    throw McpError::from('Choose a published contact alias, company.alias, company, segment or tag.');
                }
                $sql = $company
                    ? "SELECT DISTINCT m.lead_id,c.`$alias` AS attr FROM {$p}companies_leads m JOIN {$p}companies c ON c.id=m.company_id WHERE m.lead_id IN (:ids)"
                    : "SELECT id AS lead_id,`$alias` AS attr FROM {$p}leads WHERE id IN (:ids)";
            }
            foreach ($this->rows($sql, ['ids' => $ids]) as $row) {
                $attributes[$field][$row['lead_id']][] = '' === (string) $row['attr'] ? null : (string) $row['attr'];
            }
        }
        $contacts = [];
        foreach ($sends as $key => $s) {
            $id = $s['lead_id'];
            if ('' !== $value && !in_array($value, $attributes[$filterBy][$id] ?? [], true)) {
                unset($sends[$key]);
                continue;
            }
            if ('all' !== $cohort) {
                $contacts[$id][$key] = $s;
            }
        }
        foreach ($contacts as $records) {
            $m = self::metrics($records);
            $include = match ($cohort) {
                'sent' => $m['sent'],
                'opened' => $m['openers'],
                'clicked' => $m['clickers'],
                'engaged' => $m['openers'] || $m['clickers'],
                'inactive' => $m['sent'] && !$m['openers'] && !$m['clickers'],
                default => throw McpError::from('Unknown cohort. Historical bounces and unsubscribes are unavailable.'),
            };
            if (!$include) {
                foreach ($records as $key => $_) {
                    unset($sends[$key]);
                }
            }
        }

        unset($contacts);
        $groups = [];
        $bucket = ['day' => 'Y-m-d', 'week' => 'o-\WW', 'month' => 'Y-m'][$group] ?? null;
        if ($bucket) {
            $cursor = new \DateTimeImmutable($from, $zone);
            while ($cursor->format('Y-m-d') < $until) {
                $groups[$cursor->format($bucket)] = [];
                $cursor = $cursor->modify('+1 day');
            }
        } elseif ('email' === $group) {
            $groups = array_fill_keys(array_keys($emails), []);
        }
        $memberships = 0;
        foreach ($sends as $key => $s) {
            $id = $s['lead_id'];
            $keys = match ($group) {
                'step' => [$s['source_id']],
                'send_list' => [$s['list_id']],
                'email' => [$s['email_id']],
                'contact', 'frequency', 'conversion' => [$id],
                'company', 'audience' => $attributes['company' === $group ? 'company' : $dimension][$id] ?? [null],
                'day', 'week', 'month' => [(new \DateTimeImmutable($s['date_sent'], $utc))->setTimezone($zone)->format($bucket)],
                'url', 'domain' => [],
                default => throw McpError::from('Unknown grouping.'),
            };
            foreach ($keys as $k) {
                if (++$memberships > 50000) {
                    throw McpError::from('Too many overlapping memberships. Narrow the report.');
                }
                if ('' !== $value && (('audience' === $group && $dimension === $filterBy) || ('company' === $group && 'company' === $filterBy)) && $k !== $value) {
                    continue;
                }
                $groups[$k ?? ''][$key] = $s;
            }
            if (in_array($group, ['url', 'domain'], true)) {
                foreach ($s['hits'] as $hit) {
                    $k = 'domain' === $group ? strtolower((string) parse_url($hit['url'], PHP_URL_HOST)) : $hit['url'];
                    if (!isset($groups[$k][$key])) {
                        $groups[$k][$key] = $s;
                        $groups[$k][$key]['hits'] = [];
                    }
                    $groups[$k][$key]['hits'][] = $hit;
                }
            }
        }
        if ('frequency' === $group) {
            $bands = [];
            foreach ($groups as $records) {
                $n = self::metrics($records)['sent'];
                $bands[$n] = $bands[$n] ?? [];
                $bands[$n] += $records;
            }
            $groups = $bands;
        }
        $summary = self::metrics($sends);
        if ('frequency' === $group) {
            $summary += $this->health($sends, $p);
            if ('segment' === $filterBy && 'all' === $cohort && !$campaignId) {
                $members = $this->rows("SELECT m.lead_id, EXISTS (SELECT 1 FROM {$p}email_stats s
                    WHERE s.lead_id=m.lead_id AND s.email_id IN (:ids) AND s.is_failed=0) AS ever_sent
                    FROM {$p}lead_lists_leads m JOIN {$p}leads l ON l.id=m.lead_id
                    WHERE m.leadlist_id=:segment AND m.manually_removed=0", ['ids' => array_keys($emails), 'segment' => $value]);
                $summary['current_members'] = count($members);
                $summary['no_retained_send_for_selected_emails'] = count($members) - array_sum(array_column($members, 'ever_sent'));
                $summary['no_send_in_window'] = count($members) - $summary['recipients'];
            }
        }
        if ('conversion' === $group) {
            $summary += $this->conversions($groups, $p, $a, $b, $days);
            $groups = [];
        }
        $rows = [];
        foreach ($groups as $key => $records) {
            $m = self::metrics($records);
            if ($minimum > 1 && ('contact' === $group ? $m['clicks'] : $m['recipients']) < $minimum) {
                continue;
            }
            if (in_array($group, ['url', 'domain'], true)) {
                $m['ctr_pct'] = self::rate($m['clickers'], $summary['recipients']);
            }
            $row = ['key' => '' === $key ? null : $key] + $m;
            if (in_array($group, ['contact', 'company'], true)) {
                $topics = [];
                foreach ($records as $record) {
                    $topic = $emails[$record['email_id']]['topic'] ?? null;
                    if ($topic && ($record['opened'] || $record['hits'])) {
                        $topics[$topic] = true;
                    }
                }
                $row['engaged_topics'] = array_keys($topics);
            }
            if ('email' === $group) {
                $row += $emails[$key];
            }
            $rows[] = $row;
        }
        if ($internal) {
            return ['from' => $from, 'until' => $until, 'summary' => $summary, 'rows' => array_column($rows, null, 'key')];
        }
        if ($previous) {
            foreach ($rows as &$row) {
                $before = $previous['rows'][$row['key']] ?? null;
                $row['previous_sent'] = $before['sent'] ?? 0;
                $row['previous_clicks'] = $before['clicks'] ?? 0;
                $row['previous_openers'] = $before['openers'] ?? 0;
                $row['previous_ctr_pct'] = $before['ctr_pct'] ?? null;
                $row['click_change'] = $row['clicks'] - $row['previous_clicks'];
                unset($previous['rows'][$row['key']]);
            }
            unset($row);
            $previous['absent_groups'] = count($previous['rows']);
            unset($previous['rows']);
        }
        usort($rows, static function ($x, $y) use ($group) {
            $rank = match ($group) {
                'email' => $y['last_sent'] <=> $x['last_sent'],
                'contact', 'url', 'domain' => $y['clicks'] <=> $x['clicks'],
                'company' => $y['clickers'] <=> $x['clickers'],
                default => 0,
            };

            return $rank ?: strcmp((string) $x['key'], (string) $y['key']);
        });

        return [
            'dimension' => $dimension, 'filter_by' => $filterBy, 'filter' => $value, 'link' => $link, 'campaign_id' => $campaignId ?: null,
            'group' => $group, 'cohort' => $cohort, 'timezone' => $timezone, 'timestamps' => 'UTC',
            'send_utc' => [$start, $end], 'observation_utc' => [$a, $b], 'end_exclusive' => true,
            'incomplete' => max($b, $end) > gmdate('Y-m-d H:i:s'),
            'previous' => $previous, 'summary' => $summary, 'ambiguous_clicks_before_filters' => count($excluded),
            'denominators' => 'Unique nonfailed recipients per group (URL/domain CTR uses all selected recipients). Click-to-open uses openers who clicked / openers.',
            'limitations' => 'Retained sends only. Queue, delivery, historic bounce/unsubscribe and automation unavailable. First opens may be private proxies. Redirects may be scanners or operational links. Current profiles and memberships can overlap. No response means no attributed evidence.',
            'total' => count($rows), 'nextOffset' => $offset + $limit < count($rows) ? $offset + $limit : null,
            'rows' => array_slice($rows, $offset, $limit),
        ];
    }

    private function health(array $sends, string $p): array
    {
        $ids = array_values(array_unique(array_column($sends, 'lead_id')));
        $reasons = [];
        foreach ($this->rows("SELECT lead_id,reason FROM {$p}lead_donotcontact WHERE channel='email'
            AND reason<>0 AND lead_id IN (:ids)", ['ids' => $ids]) as $row) {
            $reasons[$row['reason']][$row['lead_id']] = true;
        }

        return [
            'currently_suppressed' => count(array_replace([], ...array_values($reasons))),
            'current_bounce' => count($reasons[2] ?? []),
            'current_unsubscribe' => count($reasons[1] ?? []),
            'historical_churn' => null,
        ];
    }

    private function conversions(array $groups, string $p, string $a, string $b, int $days): array
    {
        $params = ['ids' => array_keys($groups), 'a' => $a, 'b' => $b];
        $visits = $forms = [];
        foreach ($this->rows("SELECT lead_id,date_hit FROM {$p}page_hits WHERE lead_id IN (:ids) AND page_id IS NOT NULL
            AND redirect_id IS NULL AND date_hit>=:a AND date_hit<:b ORDER BY date_hit", $params) as $row) {
            $visits[$row['lead_id']][] = $row['date_hit'];
        }
        foreach ($this->rows("SELECT lead_id,date_submitted FROM {$p}form_submissions WHERE lead_id IN (:ids)
            AND date_submitted>=:a AND date_submitted<:b ORDER BY date_submitted", $params) as $row) {
            $forms[$row['lead_id']][] = $row['date_submitted'];
        }
        $visited = $converted = 0;
        foreach ($groups as $id => $records) {
            $click = self::metrics($records)['last_click'];
            if (!$click) {
                continue;
            }
            $deadline = gmdate('Y-m-d H:i:s', strtotime($click.' UTC') + $days * 86400);
            foreach ($visits[$id] ?? [] as $visit) {
                if ($visit <= $click || $visit > $deadline) {
                    continue;
                }
                ++$visited;
                foreach ($forms[$id] ?? [] as $form) {
                    if ($form > $visit && $form <= $deadline) {
                        ++$converted;
                        break;
                    }
                }
                break;
            }
        }

        return ['visitors' => $visited, 'converters' => $converted,
            'submitters_without_sequence' => count($forms) - $converted, 'visitor_to_form_pct' => self::rate($converted, $visited),
            'rule' => "Last attributed click then tracked page then any form within $days days, same contact. Association only."];
    }
}
