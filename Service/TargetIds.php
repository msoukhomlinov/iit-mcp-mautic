<?php

declare(strict_types=1);

namespace MauticPlugin\IntellectItMcpBundle\Service;

final class TargetIds
{
    public const ITEM = ['type' => 'integer', 'minimum' => 1];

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
