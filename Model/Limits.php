<?php

namespace Kanboard\Plugin\Footfall\Model;

final class Limits
{
    public const BODY_MAX = 8192;
    public const COMPAT_BODY_MAX = 16384;
    public const BATCH_MAX = 25;
    public const PATH_MAX = 255;
    public const SOURCE_MAX = 190;
    public const NAME_MAX = 64;
    public const SITE_PER_MINUTE = 600;
    public const VISITOR_PER_MINUTE = 60;
    /** App events from one address, whatever devices it claims to be. */
    public const SENDER_PER_MINUTE = 300;
    /** Page-leave beacons and Umami performance reports from one address. */
    public const BEACONS_PER_MINUTE = 60;
    public const SITES_PER_PROJECT = 20;
    public const RAW_DAYS = 30;
    public const DROP_DAYS = 90;
    public const ROLLUP_GRACE = 3600;
    public const TOP_LABELS = 200;
    public const TOP_SHOWN = 10;
    public const GEO_TICK_SECONDS = 8;
    public const GEO_MIN_BUDGET = 2;
    public const GEO_HEAD_SECONDS = 5;
    public const GEO_OUTPUT_MAX = 134217728;
    public const GEO_DOWNLOAD_MAX = 67108864;
    public const GEO_FREE_MIN = 67108864;
    public const GEO_REDIRECTS = 3;
    public const READER_VALUES_MAX = 64;
    public const READER_KEY_MAX = 64;
    public const READER_STRING_MAX = 64;
    public const READER_BYTES_MAX = 4096;
}
