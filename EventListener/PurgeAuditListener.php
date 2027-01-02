<?php

declare(strict_types=1);

namespace Jul6Art\AuditBundle\EventListener;

use Jul6Art\AuditBundle\Service\AuditLogger;
use Jul6Art\CoreBundle\Attribute\Purgeable;
use Jul6Art\CoreBundle\Event\EntityPurgedEvent;

/**
 * Records an `entity.purged` row for what `core:purge` removes.
 *
 * The purge command deliberately writes no journal of its own — it dispatches one
 * {@see EntityPurgedEvent} per removed row and leaves the tracing to whoever cares. That is
 * what let it live in `jul6art/core-bundle` without dragging an audit trail along, and this
 * listener is the other half of the contract.
 *
 * It matters more than it looks: retention deletes rows for good, and the trail is the only
 * remaining evidence that they existed. An ordinary policy leaves one row per line, naming the
 * entity, its id, its organisation and the interval that condemned it.
 *
 * ⚠️ A `bulk: true` policy leaves **one row per organisation**, with how many lines went and the
 * first and last of them. Bulk is for the tables a machine fills, where one row per line made the
 * trail grow as fast as the table shrank — and, each row being flushed over all those before it,
 * took a time that grows with the square of their number: 17 seconds for 4,000 lines, and a
 * scheduler's worker held for hours the night a table of measures first reached its retention.
 * The rows are written when the command ends, and every {@see self::LINES_PER_ROW} lines before that.
 *
 * Registered **only when both halves are present** — `symfony/console` and `symfony/lock` for
 * the command, and a `core-bundle` recent enough to dispatch the event. Nothing to configure.
 */
final class PurgeAuditListener
{
    /** How many lines one row stands for at most: what a killed purge can leave untold. */
    private const int LINES_PER_ROW = 10_000;

    /** @var array<string, array{event: EntityPurgedEvent, count: int, last: int|string|null}> */
    private array $pending = [];

    /** @var array<string, bool> */
    private array $bulk = [];

    public function __construct(
        private readonly AuditLogger $auditLogger,
        /** @var class-string */
        private readonly string $logClass = '',
    ) {
    }

    public function onEntityPurged(EntityPurgedEvent $event): void
    {
        // ⚠️ Purging the TRAIL itself is not logged: each purged row would write a fresh
        // `entity.purged` row, the table would never shrink, and the retention policy would only
        // rotate it. The row count printed by `core:purge` remains the evidence of that purge.
        if ('' !== $this->logClass && is_a($event->getEntityClass(), $this->logClass, true)) {
            return;
        }

        if (!$this->isBulk($event)) {
            // Through the connection, like the automatic listener: `log()` would leave each row in the unit of work, and
            // flush the next one over all of them — the purge of another entity manager never clears this one.
            $this->auditLogger->logWithinFlush(
                'entity.purged',
                $event->getOrganizationId(),
                null,
                $event->getEntityShortName(),
                $event->getEntityId(),
                ['reason' => self::reasonOf($event)],
            );

            return;
        }

        $key = $event->getEntityClass().'|'.$event->getInterval().'|'.$event->getOrganizationId();
        $this->pending[$key] ??= ['event' => $event, 'count' => 0, 'last' => null];
        ++$this->pending[$key]['count'];
        $this->pending[$key]['last'] = $event->getEntityId();

        if (self::LINES_PER_ROW === $this->pending[$key]['count']) {
            $this->write($this->pending[$key]);
            unset($this->pending[$key]);
        }
    }

    /**
     * The command is over, whatever its outcome: what it removed in bulk is told now.
     */
    public function onConsoleTerminate(): void
    {
        if ([] === $this->pending) {
            return;
        }

        $pending = $this->pending;
        $this->pending = [];

        $this->auditLogger->startBatch();
        try {
            foreach ($pending as $lines) {
                $this->write($lines);
            }
        } finally {
            $this->auditLogger->endBatch();
        }
    }

    /**
     * @param array{event: EntityPurgedEvent, count: int, last: int|string|null} $lines
     */
    private function write(array $lines): void
    {
        $event = $lines['event'];

        $this->auditLogger->log(
            'entity.purged',
            $event->getOrganizationId(),
            null,
            $event->getEntityShortName(),
            null,
            ['reason' => self::reasonOf($event), 'count' => $lines['count'], 'first' => $event->getEntityId(), 'last' => $lines['last']],
        );
    }

    /**
     * The event does not say which policy condemned the row: its interval does. An interval that names a parameter is only
     * known once resolved, so a bulk policy written that way is taken for it — a bulk policy never has a condition.
     */
    private function isBulk(EntityPurgedEvent $event): bool
    {
        if ('' !== $event->getCondition()) {
            return false;
        }

        return $this->bulk[$event->getEntityClass().'|'.$event->getInterval()] ??= array_any(
            new \ReflectionClass($event->getEntityClass())->getAttributes(Purgeable::class),
            static function (\ReflectionAttribute $attribute) use ($event): bool {
                $policy = $attribute->newInstance();

                return $policy->bulk && ($policy->interval === $event->getInterval() || str_contains($policy->interval, '%'));
            },
        );
    }

    private static function reasonOf(EntityPurgedEvent $event): string
    {
        return 'Retention policy: '.$event->getInterval();
    }
}
