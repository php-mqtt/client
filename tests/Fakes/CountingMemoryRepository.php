<?php

declare(strict_types=1);

namespace Tests\Fakes;

use PhpMqtt\Client\Repositories\MemoryRepository;

/**
 * In-memory repository that counts full pending-outgoing snapshot reads.
 *
 * @package Tests\Fakes
 */
final class CountingMemoryRepository extends MemoryRepository
{
    public int $pendingOutgoingSnapshotReads = 0;

    /**
     * {@inheritDoc}
     */
    public function getPendingOutgoingMessagesLastSentBefore(?\DateTime $dateTime = null): array
    {
        $this->pendingOutgoingSnapshotReads++;

        return parent::getPendingOutgoingMessagesLastSentBefore($dateTime);
    }
}
