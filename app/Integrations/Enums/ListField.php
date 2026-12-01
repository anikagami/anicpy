<?php

namespace App\Integrations\Enums;

/**
 * A normalized personal list field that a provider may or may not supply.
 *
 * Which fields apply depends on the kind of list: an anime counts episodes, and a manga counts chapters and volumes.
 * A format answers null for the fields of the other kind (see MediaType::progressCounts()).
 */
enum ListField: string
{
    case Status = 'status';
    case Score = 'score';
    case EpisodesWatched = 'episodes_watched';
    case EpisodesTotal = 'episodes_total';
    case ChaptersRead = 'chapters_read';
    case ChaptersTotal = 'chapters_total';
    case VolumesRead = 'volumes_read';
    case VolumesTotal = 'volumes_total';
    case StartedAt = 'started_at';
    case CompletedAt = 'completed_at';
    case Notes = 'notes';
}
