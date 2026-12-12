<?php

declare(strict_types=1);

namespace MauticPlugin\IntellectItMcpBundle\Service;

use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\LeadModel;

final class TargetIds
{
    public const ITEM = ['type' => 'integer', 'minimum' => 1];

    public static function contact(LeadModel $model, int $id): ?Lead
    {
        // Mautic resolves a merged-away ID to the survivor. A write must never follow it.
        $lead = $model->getEntity($id);

        return $lead && (int) $lead->getId() === $id ? $lead : null;
    }

    /** @return list<int> */
    public static function unique(mixed $ids): array
    {
        if (!is_array($ids) || !array_is_list($ids)) {
            throw McpError::from('Expected a list of IDs.');
        }
        foreach ($ids as $id) {
            if (!is_int($id) || $id < 1) {
                throw McpError::from('IDs must be positive integers.');
            }
        }

        return array_values(array_unique($ids));
    }
}
