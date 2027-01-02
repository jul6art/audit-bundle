<?php

declare(strict_types=1);

namespace Jul6Art\AuditBundle\Tests\Fixtures;

use Jul6Art\CoreBundle\Attribute\Purgeable;

/**
 * Une mesure, purgée en masse ; vide, plus tôt et ligne à ligne.
 */
#[Purgeable(field: 'takenAt', interval: '-30 days', bulk: true)]
#[Purgeable(field: 'takenAt', interval: '-7 days', condition: 'entity.isEmpty()')]
final class Reading
{
}
