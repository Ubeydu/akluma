<?php

namespace App\Enums;

/**
 * The four figures the Statistics page shows (#657). The values the user switched off are
 * stored as a JSON list in users.statistics_hidden_series.
 */
enum StatisticsSeries: string
{
    /** Money put in. */
    case PutIn = 'in';

    /** Money taken out, the classic Empty button included. */
    case TakenOut = 'out';

    /** Money left in a goal when it was finished or cancelled. */
    case Closed = 'closed';

    /** Put in minus taken out: the headline, the Net column and the net line. */
    case Net = 'net';
}
