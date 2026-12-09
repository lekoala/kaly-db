<?php

declare(strict_types=1);

namespace KalyDbExperiment\Dx026;

/**
 * Application-owned enum used by the generation experiment.
 * The generator references it through catalog metadata; it does not generate it.
 */
enum PostStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Archived = 'archived';
}
