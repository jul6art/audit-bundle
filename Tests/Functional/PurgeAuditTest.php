<?php

declare(strict_types=1);

namespace Jul6Art\AuditBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Jul6Art\AuditBundle\Tests\Fixtures\Entity\AuditLog;
use Jul6Art\AuditBundle\Tests\Fixtures\Entity\Invoice;
use Jul6Art\AuditBundle\Tests\Fixtures\Reading;
use Jul6Art\CoreBundle\Event\EntityPurgedEvent;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Le contrat entre `core:purge` et la piste d'audit.
 *
 * La commande de purge n'écrit volontairement aucun journal : elle diffuse un
 * {@see EntityPurgedEvent} par ligne supprimée et laisse la trace à qui la veut. C'est ce qui lui
 * a permis de vivre dans core-bundle sans y traîner un `AuditLogger`. Ce test vérifie l'autre
 * moitié du contrat — et il compte, parce que la rétention supprime définitivement : la ligne
 * d'audit est la seule preuve restante que la donnée a existé.
 */
#[CoversNothing]
final class PurgeAuditTest extends AbstractFunctionalTestCase
{
    public function testAPurgedRowBecomesAnAuditEntry(): void
    {
        $container = $this->boot('test', ['log_class' => AuditLog::class], withOrm: true);

        $entityManager = $container->get('doctrine.orm.default_entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        new SchemaTool($entityManager)->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        $dispatcher = $container->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        $dispatcher->dispatch(new EntityPurgedEvent(
            entityClass: Invoice::class,
            entityShortName: 'Invoice',
            entityId: 4242,
            organizationId: 7,
            interval: '-3 months',
        ), EntityPurgedEvent::NAME);

        $rows = array_values($entityManager->getRepository(AuditLog::class)->findAll());
        self::assertCount(1, $rows);

        $row = $rows[0];
        self::assertSame('entity.purged', $row->getAction());
        self::assertSame('Invoice', $row->getTargetType());
        self::assertSame('4242', $row->getTargetId());
        self::assertSame(7, $row->getOrganizationId());
        self::assertNull($row->getUserId(), "Une purge planifiée n'a pas d'acteur humain.");
        self::assertSame(
            ['reason' => 'Retention policy: -3 months'],
            $row->getPayload(),
            "L'intervalle qui a condamné la ligne doit rester lisible.",
        );
    }

    /**
     * ⚠️ Purging the TRAIL itself must not be logged. Otherwise every purged row writes a fresh
     * `entity.purged` row: the table never shrinks, and the retention policy only rotates it.
     */
    public function testPurgingTheTrailItselfWritesNothing(): void
    {
        $container = $this->boot('test', ['log_class' => AuditLog::class], withOrm: true);

        $entityManager = $container->get('doctrine.orm.default_entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        new SchemaTool($entityManager)->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        $dispatcher = $container->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        $dispatcher->dispatch(new EntityPurgedEvent(
            entityClass: AuditLog::class,
            entityShortName: 'AuditLog',
            entityId: 1,
            organizationId: null,
            interval: '-18 months',
        ), EntityPurgedEvent::NAME);

        self::assertCount(0, $entityManager->getRepository(AuditLog::class)->findAll());
    }

    /**
     * ⚠️ Une politique de masse (`bulk: true`) laisse UNE entrée par organisation, pas une par ligne. Une entrée par ligne,
     * flush compris, prenait un temps qui croît avec le carré du nombre : 4 000 lignes en 17 s. Une nuit du 2 janvier 2027,
     * elle a figé pendant des heures le worker qui joue le planificateur.
     */
    public function testABulkPurgeLeavesOneEntryByOrganisation(): void
    {
        $container = $this->boot('test', ['log_class' => AuditLog::class], withOrm: true);

        $entityManager = $container->get('doctrine.orm.default_entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        new SchemaTool($entityManager)->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        $dispatcher = $container->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        for ($id = 1; $id <= 2500; ++$id) {
            $dispatcher->dispatch(new EntityPurgedEvent(Reading::class, 'Reading', $id, 0 === $id % 5 ? 8 : 7, '-30 days'), EntityPurgedEvent::NAME);
        }

        self::assertCount(0, $entityManager->getRepository(AuditLog::class)->findAll(), 'Rien avant la fin de la commande.');

        $this->endTheCommand($dispatcher);
        $this->endTheCommand($dispatcher);

        $entries = array_map(
            static fn (AuditLog $row): array => [$row->getAction(), $row->getTargetType(), $row->getTargetId(), $row->getOrganizationId(), $row->getPayload()],
            array_values($entityManager->getRepository(AuditLog::class)->findBy([], ['id' => 'ASC'])),
        );
        self::assertSame([
            ['entity.purged', 'Reading', null, 7, ['reason' => 'Retention policy: -30 days', 'count' => 2000, 'first' => 1, 'last' => 2499]],
            ['entity.purged', 'Reading', null, 8, ['reason' => 'Retention policy: -30 days', 'count' => 500, 'first' => 5, 'last' => 2500]],
        ], $entries);
    }

    /**
     * La même entité peut avoir une politique de masse et une autre, avec condition : chaque ligne de celle-ci garde son entrée.
     */
    public function testAPolicyWithAConditionKeepsOneEntryByRow(): void
    {
        $container = $this->boot('test', ['log_class' => AuditLog::class], withOrm: true);

        $entityManager = $container->get('doctrine.orm.default_entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        new SchemaTool($entityManager)->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        $dispatcher = $container->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        foreach ([1, 2] as $id) {
            $dispatcher->dispatch(new EntityPurgedEvent(Reading::class, 'Reading', $id, null, '-7 days', 'entity.isEmpty()'), EntityPurgedEvent::NAME);
        }

        self::assertSame(0, $entityManager->getUnitOfWork()->size(), "Les entrées ne s'accumulent pas : chacune serait relue à la suivante.");
        self::assertSame(['1', '2'], array_map(static fn (AuditLog $row): ?string => $row->getTargetId(), array_values($entityManager->getRepository(AuditLog::class)->findAll())));
    }

    private function endTheCommand(EventDispatcherInterface $dispatcher): void
    {
        $dispatcher->dispatch(new ConsoleTerminateEvent(new Command('core:purge'), new ArrayInput([]), new NullOutput(), Command::SUCCESS), ConsoleEvents::TERMINATE);
    }
}
