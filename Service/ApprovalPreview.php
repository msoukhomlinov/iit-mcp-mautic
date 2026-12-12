<?php

declare(strict_types=1);

namespace MauticPlugin\IntellectItMcpBundle\Service;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;

/** Display only. Apply still checks the tool's existing confirmation arguments. */
final class ApprovalPreview
{
    public const META_KEY = 'intellectit-mautic/approvalPreview';
    public const SEND = 'mautic_send_email';
    public const DELETE = 'mautic_delete_record';
    public const MERGE = 'mautic_merge_contacts';

    public function __construct(private readonly CoreParametersHelper $parameters)
    {
    }

    public function requiresApproval(): bool
    {
        return 'unattended' !== $this->parameters->get('intellectit_mcp_caller_mode', 'attended');
    }

    /**
     * @param array<string, mixed> $preview
     * @param array<int, list<int>> $segmentGroups The ordered groups used for delivery.
     */
    public function send(array $preview, array $segmentGroups): CallToolResult
    {
        $emailId = (int) $preview['email']['id'];
        $count = $preview['recipient_count'];
        $facts = [
            'Email ID' => $emailId,
            'Recipient count' => $count,
            'Target mode' => $preview['mode'],
            'Limit per send' => $preview['max_recipients_per_call'],
        ];
        if ('contacts' === $preview['mode']) {
            $sample = array_column($preview['recipients'], 'id');
            $facts[count($sample) < $count ? 'Recipient ID sample' : 'Recipient IDs'] = implode(', ', $sample);
            $facts['Do Not Contact'] = $preview['ignore_dnc'] ? 'Operator override active' : 'Excluded';
        } else {
            $segments = $preview['targets']['segmentIds'];
            $facts['Selected segments'] = count($segments);
            $facts[count($segments) > 10 ? 'Selected segment ID sample' : 'Selected segment IDs'] = implode(', ', array_slice($segments, 0, 10));
            $facts['Pending contacts'] = $preview['pending_total'];
            $facts['Mautic broadcasts'] = 'The separate Mautic scheduler can send this email to all its segments.';
        }

        $operations = [];
        foreach ($segmentGroups ?: [0 => $preview['recipients']] as $segmentId => $recipients) {
            $meaning = $segmentId
                ? sprintf('Send email #%d to up to %d eligible recipients in segment #%d.', $emailId, count($recipients), $segmentId)
                : sprintf('Send email #%d to %d eligible contacts.', $emailId, $count);
            $operations[] = self::write(self::SEND, $meaning);
            $operations[] = self::write('mautic_discard_send_deferrals', 'Remove any frequency queue entries created by this batch.');
        }

        return $this->result(
            $preview, self::SEND.':'.$emailId, $preview['targets_hash'],
            'Send email', 'Skip send', 'Deliver the email to the eligible recipients. Delivery cannot be undone.',
            $facts, $operations,
        );
    }

    /** @param array<string, mixed> $preview */
    public function delete(array $preview): CallToolResult
    {
        $type = $preview['type'];
        $id = $preview['id'];
        $plan = self::DELETE.':'.$type.':'.$id;
        $effect = sprintf('Permanently delete %s #%d and remove its dependent links. This cannot be undone.', $type, $id);

        return $this->result(
            $preview, $plan, self::hashPin($plan, $preview['name']),
            'Delete '.$type, 'Keep '.$type, $effect,
            ['Record type' => $type, 'Record ID' => $id] + $preview['impact'],
            [self::write(self::DELETE, $effect)],
        );
    }

    private static function mergePlan(int $winnerId, int $loserId): string
    {
        return self::MERGE.':'.$winnerId.':'.$loserId;
    }

    public static function mergeHash(int $winnerId, int $loserId): string
    {
        return self::hashPin(self::mergePlan($winnerId, $loserId), $loserId);
    }

    /** @param array<string, mixed> $preview */
    public function merge(array $preview): CallToolResult
    {
        $winner = $preview['winner'];
        $loser = $preview['loser'];
        $plan = self::mergePlan($winner['id'], $loser['id']);

        return $this->result(
            $preview, $plan, $preview['merge_hash'],
            'Merge contacts', 'Keep both contacts', 'Combine the contacts and permanently delete the merged contact.',
            [
                'Keep contact ID' => $winner['id'],
                'Remove contact ID' => $loser['id'],
                'Points on kept contact' => $winner['points'].' → '.$preview['points_after'],
                'Conflicting fields' => count($preview['fields_differ']),
                'Field conflicts' => 'Mautic uses the more recently modified contact when merging conflicting values.',
            ],
            [
                self::write(self::MERGE, sprintf('Combine activity, profile values, tags and points into contact #%d.', $winner['id'])),
                self::write(self::DELETE, sprintf('Delete merged contact #%d.', $loser['id'])),
            ],
        );
    }

    private static function hashPin(string $plan, string|int $proof): string
    {
        return hash('sha256', json_encode([$plan, $proof], JSON_THROW_ON_ERROR));
    }

    /** @return array{op: string, kind: 'write', meaning: string} */
    private static function write(string $op, string $meaning): array
    {
        return ['op' => $op, 'kind' => 'write', 'meaning' => $meaning];
    }

    /**
     * @param array<string, mixed> $preview
     * @param array<string, string|int> $facts
     * @param list<array{op: string, kind: 'write', meaning: string}> $operations
     */
    private function result(array $preview, string $plan, string $hash, string $approve, string $decline, string $effect, array $facts, array $operations): CallToolResult
    {
        $requiresApproval = $this->requiresApproval();
        $presentation = [
            'v' => 1,
            'origin' => 'connector_preview',
            'question' => $approve.'?',
            'effect' => $effect,
            'facts' => [],
            'buttons' => ['approve' => $approve, 'decline' => $decline],
            'operations' => $operations,
        ];
        foreach ($facts as $label => $value) {
            $presentation['facts'][] = ['label' => $label, 'value' => (string) $value];
        }

        $lines = $requiresApproval ? [$presentation['question'], $presentation['effect']] : [$presentation['effect']];
        foreach ($presentation['facts'] as $fact) {
            $lines[] = $fact['label'].': '.$fact['value'];
        }
        foreach ($presentation['operations'] as $index => $operation) {
            $lines[] = ($index + 1).'. '.$operation['meaning'];
        }
        if ($requiresApproval) {
            $lines[] = 'Options: '.$presentation['buttons']['approve'].' / '.$presentation['buttons']['decline'];
        }

        return new CallToolResult(
            [new TextContent($preview), new TextContent(implode("\n", $lines))],
            structuredContent: $preview,
            meta: [self::META_KEY => [
                'v' => 1,
                'plan' => $plan,
                'planHash' => $hash,
                'expiresAt' => null,
                'requiresApproval' => $requiresApproval,
                'presentation' => $presentation,
            ]],
        );
    }
}
