<?php

namespace App\Enums;

/**
 * Whether a feature needs the paid plan (#951). Stored as its string value in
 * config/features.php, one per Feature case.
 */
enum FeatureTier: string
{
    /** Open to everyone, always. */
    case Free = 'free';

    /** Open to everyone until the paid plan launches, then only to users with premium. */
    case Premium = 'premium';
}
