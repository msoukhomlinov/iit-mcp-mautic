<?php

declare(strict_types=1);

namespace MauticPlugin\IntellectItMcpBundle\Tools;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Mautic\ChannelBundle\ChannelEvents;
use Mautic\ChannelBundle\Event\MessageQueueEvent;
use Psr\Log\LoggerInterface;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\EmailBundle\EmailEvents;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Event\EmailStatEvent;
use Mautic\EmailBundle\Model\EmailModel;
use Mautic\LeadBundle\Entity\DoNotContact as DncEntity;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\DoNotContact;
use Mautic\LeadBundle\Model\LeadModel;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\Result\CallToolResult;
use MauticPlugin\IntellectItMcpBundle\Service\ApprovalPreview;
use MauticPlugin\IntellectItMcpBundle\Service\McpError;
use MauticPlugin\IntellectItMcpBundle\Service\TargetIds;
use Mcp\Server\RequestContext;
use MauticPlugin\IntellectItMcpBundle\Service\McpUserContext;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Real email sending (scope mcp:send, off unless intellectit_mcp_allow_send).
 * Every send is previewed first: mautic_send_email without confirm=true only
 * returns the preview. Do-Not-Contact contacts are excluded unless the
 * operator set intellectit_mcp_send_ignore_dnc (direct contact sends only:
 * segment sends always skip them). Publishing an email
 * stays with a person: unpublished emails are never sent.
 */
class SendTools
{
    public function __construct(
        private readonly McpUserContext $auth,
        private readonly EmailModel $emails,
        private readonly LeadModel $leads,
        private readonly DoNotContact $dnc,
        private readonly CoreParametersHelper $parameters,
        private readonly Connection $db,
        private readonly LoggerInterface $logger,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly ApprovalPreview $approvalPreview,
    ) {
    }

    /**
     * Preview a send without sending anything: who would receive the email, who is excluded and why, and what could stop the send. Do Not Contact is enforced for segments and by default for direct contacts. Check ignore_dnc and warnings for a direct-send override. Target either contacts (contactIds) or segments (segmentIds), not both. Call this before mautic_send_email and check the result (an attending person sees it first).
     *
     * @param int       $emailId    Email ID
     * @param list<int> $contactIds Contacts to email directly
     * @param list<int> $segmentIds Segments of a segment email (must be segments the email is assigned to)
     *
     * @return array<string, mixed>|CallToolResult
     */
    public function previewEmailSend(RequestContext $context, int $emailId, #[Schema(items: TargetIds::ITEM)] array $contactIds = [], #[Schema(items: TargetIds::ITEM)] array $segmentIds = []): array|CallToolResult
    {
        $plan = $this->plan($context, $emailId, $contactIds, $segmentIds, 'view');
        $preview = $plan['preview'];
        $this->auditPreview($emailId, $preview, 'preview');

        return $preview['can_send'] ? $this->approvalPreview->send($preview, $plan['segmentGroups']) : $preview;
    }

    /**
     * Record that a send was previewed (who looked at what), so a later send can be traced to its preview. Not counted against the hourly limit.
     *
     * @param array<string, mixed> $preview
     */
    private function auditPreview(int $emailId, array $preview, string $via): void
    {
        // The id lists are capped (the input can be far larger than a send), and a failing audit write must not break a preview.
        $targets = array_map(static fn (array $ids): array => array_slice($ids, 0, 100), $preview['targets']);
        try {
            $this->auth->audit('email', $emailId, 'send_preview', [
                'mode'            => $preview['mode'],
                'targets'         => $targets,
                'targets_hash'    => $preview['targets_hash'],
                'recipient_count' => $preview['recipient_count'],
                'can_send'        => $preview['can_send'],
                'blockers'        => $preview['blockers'],
                'call'            => $via,
            ]);
        } catch (\Throwable) {
        }
    }

    /**
     * Send an email to real recipients. Without confirm=true nothing is sent and the preview is returned. Check the preview (an attending person must see it and agree) and call again with confirm=true, the preview's recipient_count and targets_hash, and the same contactIds/segmentIds. The email must be published (a person publishes it in Mautic). Prior recipients are skipped. Do Not Contact is enforced except when the operator overrides it for direct sends (ignore_dnc=true in the preview). Sends are capped per call; segment sends need an extra operator setting.
     *
     * @param int       $emailId    Email ID
     * @param list<int> $contactIds Contacts to email directly
     * @param list<int> $segmentIds Segments of a segment email (must be segments the email is assigned to)
     * @param bool      $confirm    true = really send what the preview shows
     * @param int|null  $expectedRecipientCount With confirm=true: the recipient_count the preview showed. The send is refused if the recipients now differ.
     * @param string    $targetsHash With confirm=true: the preview's targets_hash, binding the message, sender, Do Not Contact policy, selection and resolved recipient IDs and addresses.
     *
     * @return array<string, mixed>|CallToolResult
     */
    public function sendEmail(RequestContext $context, int $emailId, #[Schema(items: TargetIds::ITEM)] array $contactIds = [], #[Schema(items: TargetIds::ITEM)] array $segmentIds = [], bool $confirm = false, #[Schema(minimum: 0)] ?int $expectedRecipientCount = null, string $targetsHash = ''): array|CallToolResult
    {
        if (!$confirm) {
            return $this->sendPlanned($context, $emailId, $contactIds, $segmentIds, false, $expectedRecipientCount, $targetsHash);
        }
        // One confirmed send at a time: the hourly limit check and the audit row that counts it must not interleave.
        if (1 !== (int) $this->db->fetchOne("SELECT GET_LOCK('intellectit_mcp_send', 10)")) {
            throw McpError::from('Another send is in progress on this instance. Try again in a moment.', McpError::BLOCKED_BY_POLICY);
        }
        try {
            return $this->sendPlanned($context, $emailId, $contactIds, $segmentIds, true, $expectedRecipientCount, $targetsHash);
        } finally {
            $this->db->fetchOne("SELECT RELEASE_LOCK('intellectit_mcp_send')");
        }
    }

    /**
     * @param list<int> $contactIds
     * @param list<int> $segmentIds
     *
     * @return array<string, mixed>|CallToolResult
     */
    private function sendPlanned(RequestContext $context, int $emailId, array $contactIds, array $segmentIds, bool $confirm, ?int $expectedRecipientCount, string $targetsHash): array|CallToolResult
    {
        $plan    = $this->plan($context, $emailId, $contactIds, $segmentIds, 'edit');
        $preview = $plan['preview'];
        if (!$confirm) {
            $this->auditPreview($emailId, $preview, 'send_without_confirm');
            if (!$preview['can_send']) {
                return ['sent' => false, 'message' => 'Nothing sent. Check the blockers and preview again.'] + $preview;
            }
            $next = $this->approvalPreview->requiresApproval()
                ? 'Show this preview to the user and call again with confirm=true after they agree.'
                : 'Check this preview against your task, then call again with confirm=true, expectedRecipientCount and targetsHash.';

            return $this->approvalPreview->send(['sent' => false, 'message' => 'Nothing sent. '.$next] + $preview, $plan['segmentGroups']);
        }
        if ([] !== $preview['blockers']) {
            $this->auth->audit('email', $emailId, 'send_blocked', ['mode' => $preview['mode'], 'targets_hash' => $preview['targets_hash'], 'blockers' => $preview['blockers']]);
            throw McpError::from('Not sent: '.implode(' ', $preview['blockers']));
        }

        if ('' === $targetsHash || !hash_equals($preview['targets_hash'], $targetsHash)) {
            $this->auth->audit('email', $emailId, 'send_blocked', ['mode' => $preview['mode'], 'reason' => 'targets_hash', 'targets_hash' => $targetsHash]);
            throw McpError::from('Not sent: targetsHash does not match the current email, Do Not Contact policy, selection or recipients. Preview again and confirm with the new targets_hash.');
        }
        if (null === $expectedRecipientCount) {
            throw McpError::from(sprintf('Pass expectedRecipientCount (the preview shows %d) to confirm this send.', $preview['recipient_count']));
        }
        if ($expectedRecipientCount !== $preview['recipient_count']) {
            $this->auth->audit('email', $emailId, 'send_blocked', ['mode' => $preview['mode'], 'targets_hash' => $preview['targets_hash'], 'expected' => $expectedRecipientCount, 'actual' => $preview['recipient_count']]);
            throw McpError::from(sprintf('Not sent: you expected %d recipients but %d would receive it now. Preview again and confirm the new number (with the attending person, if any).', $expectedRecipientCount, $preview['recipient_count']));
        }

        /** @var Email $email */
        $email = $plan['email'];
        $exclusions = array_intersect_key($preview, ['excluded' => true]);
        try {
            [$result, $budgetCount] = $this->deliver($email, $plan['recipients'], $plan['segmentGroups'], $preview['ignore_dnc'] ?? false);
        } catch (\Throwable $e) {
            // Mautic may have sent some before failing: count the planned recipients against the hourly limit.
            try {
                $this->auth->audit('email', (int) $email->getId(), 'send', ['mode' => $preview['mode'], 'targets_hash' => $preview['targets_hash'], 'contactIds' => $contactIds, 'segmentIds' => $segmentIds, 'budget_count' => $preview['recipient_count'], 'error' => $e->getMessage()] + $exclusions);
            } catch (\Throwable $auditError) {
                // the delivery error below matters more than a failed audit write; the hourly cap reads this audit row, so log it
                $this->logger->error('MCP send audit write failed after a delivery error; the hourly cap does not count this send.', ['exception' => $auditError]);
            }
            throw $e;
        }
        // The email is already out: a failed audit write must not turn this into an error (the client would retry).
        $auditFailed = false;
        try {
            $this->auth->audit('email', (int) $email->getId(), 'send', [
                'mode'         => $preview['mode'],
                'targets_hash' => $preview['targets_hash'],
                'contactIds'   => $contactIds,
                'segmentIds'   => $segmentIds,
                'sent'         => $result['sent_count'],
                'queued'       => $result['queued_count'],
                'failed'       => $result['failed_count'],
                'skipped'      => $result['skipped_count'],
                'budget_count' => $budgetCount,
                'cap'          => $preview['max_recipients_per_call'],
                'dnc_override' => $preview['ignore_dnc'] ?? false,
            ] + $exclusions);
        } catch (\Throwable $auditError) {
            // The hourly cap reads this audit row.
            $auditFailed = true;
            $this->logger->error('MCP send audit write failed; the hourly cap does not count this send.', ['exception' => $auditError]);
        }

        return $result + $exclusions + ['email' => ['id' => $email->getId(), 'name' => $email->getName()]] + ($auditFailed ? ['audit' => 'failed'] : []);
    }

    /**
     * @param array<int, array<string, mixed>> $recipients
     * @param array<int, list<int>>            $segmentGroups
     *
     * @return array{array<string, mixed>, int}
     */
    private function deliver(Email $email, array $recipients, array $segmentGroups, bool $ignoreDnc): array
    {
        $sent = 0;
        $queued = 0;
        $budgetCount = 0;
        $failures = [];
        foreach ($segmentGroups ?: [0 => array_keys($recipients)] as $segmentId => $ids) {
            $batch = array_intersect_key($recipients, array_flip($ids));
            $options = [
                'source'        => ['mcp', 0],
                'allowResends'  => false,
                'ignoreDNC'     => $ignoreDnc,
                'return_errors' => true,
            ];
            if ($segmentId) {
                // Recheck exclusions without filling gaps or substituting a changed address.
                $current = $this->segmentPendingQuery($email, [$segmentId])
                    ->select('l.id', 'l.email')
                    ->andWhere('l.id IN (:confirmedIds)')
                    ->setParameter('confirmedIds', $ids, ArrayParameterType::INTEGER)
                    ->executeQuery()->fetchAllKeyValue();
                $batch = array_filter($batch, static fn (array $r): bool => ($current[$r['id']] ?? null) === $r['email']);
                $options = [
                    'source'        => ['email', $email->getId()],
                    'listId'        => $segmentId,
                    'customHeaders' => ['Precedence' => 'Bulk', 'X-EMAIL-ID' => $email->getId()],
                    'ignoreDNC'     => false,
                ] + $options;
            }
            if ([] === $batch) {
                continue;
            }
            [$errors, $recorded, $deferred, $discarded] = $this->sendBatch($email, $batch, $options);
            $sent += $recorded;
            $queued += $deferred;
            $budgetCount += count($batch) - count($errors) - $discarded;
            $failures += $errors;
        }

        $failed = count($failures);
        // Confirmed recipients can drop out during the eligibility recheck or inside Mautic without an error.
        $skipped = count($recipients) - $sent - $queued - $failed;
        $result = ['sent' => true, 'sent_count' => $sent, 'queued_count' => $queued, 'failed_count' => $failed, 'skipped_count' => $skipped];
        if ($queued > 0) {
            $result['message'] = 'Mautic deferred recipients due to frequency limits. This tool removes any queue entries it creates because a retry would look up their addresses again.';
        }
        if ([] !== $failures && [] === $segmentGroups) {
            $result['failures'] = array_map('strval', array_slice($failures, 0, 10, true));
        }

        return [$result, $budgetCount];
    }

    /**
     * @param array<int, array<string, mixed>> $batch
     * @param array<string, mixed>            $options
     *
     * @return array{array<int, string>, int, int, int}
     */
    private function sendBatch(Email $email, array $batch, array $options): array
    {
        $queuedIds = [];
        $captureQueue = static function (MessageQueueEvent $event) use ($email, $batch, &$queuedIds): void {
            $message = $event->getMessageQueue();
            $leadId = $message->getLead()?->getId();
            if ('email' === $message->getChannel() && $email->getId() === (int) $message->getChannelId()
                && 0 === $message->getMaxAttempts() && isset($batch[$leadId])) {
                $queuedIds[$message->getId()] = $leadId;
            }
        };
        $statIds = [];
        [$source, $sourceId] = $options['source'];
        $captureStats = static function (EmailStatEvent $event) use ($source, $sourceId, $batch, &$statIds): void {
            foreach ($event->getStats() as $stat) {
                if ($source === $stat->getSource() && $sourceId === $stat->getSourceId()
                    && isset($batch[$stat->getLead()?->getId()])) {
                    $statIds[] = $stat->getId();
                }
            }
        };
        $this->dispatcher->addListener(ChannelEvents::MESSAGE_QUEUED, $captureQueue);
        $this->dispatcher->addListener(EmailEvents::ON_EMAIL_STAT_POST_SAVE, $captureStats);
        try {
            // Mautic's frequency queue reloads contact addresses. Keep frequency limits without scheduling delivery.
            $errors = $this->emails->sendEmail($email, $batch, ['email_attempts' => 0] + $options);
        } finally {
            $this->dispatcher->removeListener(ChannelEvents::MESSAGE_QUEUED, $captureQueue);
            $this->dispatcher->removeListener(EmailEvents::ON_EMAIL_STAT_POST_SAVE, $captureStats);
            if ([] !== $queuedIds) {
                $this->db->executeStatement(
                    'DELETE FROM '.MAUTIC_TABLE_PREFIX.'message_queue WHERE id IN (:ids)',
                    ['ids' => array_keys($queuedIds)],
                    ['ids' => ArrayParameterType::INTEGER],
                );
            }
        }

        if (false === $errors) {
            throw McpError::from('Mautic did not send the email.');
        }
        // Mautic saves stats before transport and removes failed sends when it flushes.
        $sentIds = [] === $statIds ? [] : $this->db->fetchFirstColumn(
            'SELECT DISTINCT lead_id FROM '.MAUTIC_TABLE_PREFIX.'email_stats WHERE id IN (:ids)',
            ['ids' => $statIds],
            ['ids' => ArrayParameterType::INTEGER],
        );

        $errors = array_intersect_key(is_array($errors) ? $errors : [], $batch);
        $discarded = array_unique($queuedIds);
        // Mautic can defer a recipient using an existing queue row without dispatching another event.
        $unrecorded = array_diff(array_keys($batch), $sentIds, array_keys($errors), $discarded);
        $stillQueued = [] === $unrecorded ? 0 : (int) $this->db->fetchOne(
            'SELECT COUNT(DISTINCT lead_id) FROM '.MAUTIC_TABLE_PREFIX."message_queue WHERE channel = 'email' AND channel_id = :email AND lead_id IN (:ids) AND success = 0 AND attempts < max_attempts",
            ['email' => $email->getId(), 'ids' => $unrecorded],
            ['ids' => ArrayParameterType::INTEGER],
        );

        return [$errors, count($sentIds), count($discarded) + $stillQueued, count($discarded)];
    }

    /** @param list<int> $segmentIds */
    private function segmentPendingQuery(Email $email, array $segmentIds): QueryBuilder
    {
        return $this->emails->getRepository()->getEmailPendingQuery(
            $email->getId(),
            $email->getRelatedEntityIds(),
            $segmentIds,
            sendStopDate: $email->isSegmentEmail() && !$email->getContinueSending() ? $email->getPublishUp() : null,
        );
    }

    /**
     * Contacts that already have a delivery record of this email.
     *
     * @param list<int> $contactIds
     *
     * @return array<int, true>
     */
    private function alreadySent(int $emailId, array $contactIds): array
    {
        if ([] === $contactIds) {
            return [];
        }
        $prefix = defined('MAUTIC_TABLE_PREFIX') ? (string) MAUTIC_TABLE_PREFIX : '';
        $ids    = $this->db->fetchFirstColumn(
            "SELECT DISTINCT lead_id FROM {$prefix}email_stats WHERE email_id = :email AND lead_id IN (:ids)",
            ['email' => $emailId, 'ids' => $contactIds],
            ['ids' => ArrayParameterType::INTEGER],
        );

        return array_fill_keys(array_map('intval', $ids), true);
    }

    /** Send budget used in the last hour, from the audit log (all users). */
    private function sendBudgetUsedInLastHour(): int
    {
        $prefix = defined('MAUTIC_TABLE_PREFIX') ? (string) MAUTIC_TABLE_PREFIX : '';
        $rows   = $this->db->fetchFirstColumn(
            "SELECT details FROM {$prefix}audit_log WHERE bundle = 'intellectit_mcp' AND object = 'email' AND action = 'send' AND date_added >= :since",
            ['since' => date('Y-m-d H:i:s', time() - 3600)], // the audit log writes date_added in PHP's default timezone
        );
        $sum = 0;
        foreach ($rows as $details) {
            $decoded = @unserialize((string) $details, ['allowed_classes' => false]); // the audit log stores details serialized
            $sum    += is_array($decoded) ? (int) ($decoded['budget_count'] ?? $decoded['sent'] ?? 0) : 0;
        }

        return $sum;
    }

    /**
     * @param list<int> $contactIds
     * @param list<int> $segmentIds
     *
     * @return array{preview: array<string, mixed>, email: Email, recipients: array<int, array<string, mixed>>, segmentGroups: array<int, list<int>>}
     */
    private function plan(RequestContext $context, int $emailId, array $contactIds, array $segmentIds, string $leadAction): array
    {
        $contactIds = TargetIds::unique($contactIds);
        $segmentIds = TargetIds::unique($segmentIds);
        if (($contactIds === []) === ($segmentIds === [])) {
            throw McpError::from('Give either contactIds or segmentIds (exactly one of them).');
        }
        $email = $this->emails->getEntity($emailId);
        if (!$email instanceof Email || !$email->getId()) {
            throw McpError::from(sprintf('Email %d not found.', $emailId));
        }
        $this->auth->requireEntityAccess($context, $email, 'email:emails', 'view');

        $cap      = max(1, (int) $this->parameters->get('intellectit_mcp_send_max_recipients', 100));
        $blockers = [];
        $warnings = [];
        if (!$email->isPublished()) {
            $blockers[] = 'The email is not published. A person must publish it in Mautic first.';
        }

        $recipients    = [];
        $segmentGroups = [];
        $preview       = ['email' => ['id' => $email->getId(), 'name' => $email->getName(), 'subject' => $email->getSubject(), 'published' => $email->isPublished()], 'max_recipients_per_call' => $cap];

        if ([] !== $contactIds) {
            if (count($contactIds) > $cap) {
                $blockers[] = sprintf('%d contacts given, at most %d per call.', count($contactIds), $cap);
            }
            $ignoreDnc = filter_var($this->parameters->get('intellectit_mcp_send_ignore_dnc', false), FILTER_VALIDATE_BOOLEAN);
            $excluded  = ['do_not_contact' => [], 'no_valid_email' => [], 'already_sent' => []];
            $alreadySent = $this->alreadySent((int) $email->getId(), array_slice($contactIds, 0, $cap + 1));
            foreach (array_slice($contactIds, 0, $cap + 1) as $id) {
                $lead = TargetIds::contact($this->leads, $id);
                if (!$lead instanceof Lead || !$lead->getId()) {
                    throw McpError::from(sprintf('Contact %d not found.', $id));
                }
                $this->auth->requireEntityAccess($context, $lead, 'lead:leads', $leadAction);
                $address = $lead->getEmail();
                if (false === filter_var($address, FILTER_VALIDATE_EMAIL)) {
                    $excluded['no_valid_email'][] = $id;
                    continue;
                }
                if (!$ignoreDnc && DncEntity::IS_CONTACTABLE !== $this->dnc->isContactable($lead, 'email')) {
                    $excluded['do_not_contact'][] = $id;
                    continue;
                }
                if (isset($alreadySent[$id])) {
                    // Mautic would skip them (allowResends is off): list them instead of counting them as recipients.
                    $excluded['already_sent'][] = $id;
                    continue;
                }
                $fields = array_merge($lead->getProfileFields(), ['id' => $id, 'email' => $address]);
                $fields['owner_id'] = $lead->getOwner()?->getId();
                $recipients[$id] = $fields;
            }
            if ($ignoreDnc) {
                $warnings[] = 'The operator setting intellectit_mcp_send_ignore_dnc is on: contacts on the Do Not Contact list are NOT excluded.';
            }
            $preview += [
                'mode'             => 'contacts',
                'targets'          => ['contactIds' => $contactIds],
                'excluded'         => $excluded,
                'ignore_dnc'       => $ignoreDnc,
            ];
            if ([] === $recipients && [] === $blockers) {
                $blockers[] = 'No eligible recipients.';
            }
        } else {
            if ('list' !== $email->getEmailType()) {
                $blockers[] = 'Only segment emails can be sent to segments; this is a template email. Send it to contacts, or use it in a campaign.';
            }
            if (!filter_var($this->parameters->get('intellectit_mcp_allow_segment_send', false), FILTER_VALIDATE_BOOLEAN)) {
                $blockers[] = 'Sending to segments is switched off on this instance (intellectit_mcp_allow_segment_send).';
            }
            // A segment holds other people's contacts too: same level as a direct send to them (view to preview, edit to send).
            $this->auth->require($context, "lead:leads:{$leadAction}other");
            $assigned = [];
            foreach ($email->getLists() as $list) {
                $assigned[(int) $list->getId()] = $list;
            }
            $perList = [];
            foreach ($segmentIds as $sid) {
                if (!isset($assigned[$sid])) {
                    throw McpError::from(sprintf('Segment %d is not one of the segments this email is assigned to (%s).', $sid, [] === $assigned ? 'none' : implode(', ', array_keys($assigned))));
                }
                $this->auth->requireEntityAccess($context, $assigned[$sid], 'lead:lists', 'view');
                $count     = (int) $this->emails->getPendingLeads($email, $sid, true);
                $perList[] = ['segment_id' => $sid, 'name' => $assigned[$sid]->getName(), 'pending_contacts' => $count];
                $lastId = 0;
                while (count($recipients) < $cap) {
                    $limit = $cap - count($recipients);
                    $batch = $this->segmentPendingQuery($email, [$sid])
                        ->andWhere('l.id > :lastId')->setParameter('lastId', $lastId)
                        ->orderBy('l.id', 'ASC')->setMaxResults($limit)
                        ->executeQuery()->fetchAllAssociative();
                    foreach ($batch as $lead) {
                        $lastId = $lead['id'] = (int) $lead['id'];
                        if (!isset($recipients[$lastId]) && false !== filter_var($lead['email'], FILTER_VALIDATE_EMAIL)) {
                            $recipients[$lastId] = $lead;
                            $segmentGroups[$sid][] = $lastId;
                        }
                    }
                    if (count($batch) < $limit) {
                        break;
                    }
                }
            }
            $pending = count($perList) === 1 ? $perList[0]['pending_contacts'] : (int) $this->emails->getPendingLeads($email, $segmentIds, true);
            $preview += [
                'mode'             => 'segments',
                'targets'          => ['segmentIds' => $segmentIds],
                'pending_total'    => $pending,
                'segments'         => $perList,
                'note'             => 'Mautic pending counts apply its segment exclusions. Delivery skips invalid addresses and includes each contact at most once.',
            ];
            $warnings[] = 'Once a person publishes a segment email, Mautic\'s own broadcast (mautic:broadcasts:send, run by cron) can also send it to ALL its segments, outside the per-call and hourly caps of this tool.';
            if ($pending > $cap) {
                $warnings[] = sprintf('%d contacts are pending but one call sends at most %d; preview again to send to any remaining eligible contacts.', $pending, $cap);
            }
            if ([] === $recipients && [] === $blockers) {
                $blockers[] = 'No pending recipients.';
            }
        }

        $identities = array_values(array_map(static fn (array $r): array => ['id' => $r['id'], 'email' => $r['email']], $recipients));
        $preview['recipient_count'] = count($identities);
        $preview['recipients'] = array_map(static fn (array $identity): array => ['id' => $identity['id']], array_slice($identities, 0, 10));
        $preview['targets_hash'] = hash('sha256', json_encode([
            $emailId, $email->getRevision(), $email->getSubject(), $email->getPreheaderText(),
            $email->getCustomHtml(), $email->getPlainText(), $email->getContent(), $email->getTemplate(),
            $email->getFromName(), $email->getFromAddress(), $email->getReplyToAddress(), $email->getBccAddress(),
            $email->getHeaders(), $email->getUseOwnerAsMailer(), $email->getCategory()?->getId(), $email->getSendToDnc(),
            $preview['ignore_dnc'] ?? false, $preview['targets'], $identities,
        ], JSON_THROW_ON_ERROR));

        $perHour = max(0, (int) $this->parameters->get('intellectit_mcp_send_max_per_hour', 500));
        if ($perHour > 0) {
            $already = $this->sendBudgetUsedInLastHour();
            $preview += ['sent_last_hour' => $already, 'max_recipients_per_hour' => $perHour];
            if ($already + (int) $preview['recipient_count'] > $perHour) {
                $blockers[] = sprintf('Hourly limit: %d recipients already counted in the last hour, this send needs room for %d, the limit is %d (intellectit_mcp_send_max_per_hour). Try again later.', $already, $preview['recipient_count'], $perHour);
            }
        }

        return [
            'preview'       => $preview + ['warnings' => $warnings, 'blockers' => $blockers, 'can_send' => [] === $blockers],
            'email'         => $email,
            'recipients'    => $recipients,
            'segmentGroups' => $segmentGroups,
        ];
    }
}
