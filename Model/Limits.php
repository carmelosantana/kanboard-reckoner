<?php

namespace Kanboard\Plugin\Reckoner\Model;

final class Limits
{
    public const EXPRESSION_MAX_CHARS = 500;
    public const TOKENS_MAX = 200;
    public const DEPTH_MAX = 32;
    public const EXPONENT_MAX = 1000;
    public const LITERAL_ABS_MAX = 1e15;
    public const RESULT_ABS_MAX = 1e300;
    public const DAY_OFFSET_MAX = 36500;
    public const WORKDAYS_MAX = 3650;
    public const SHEET_LINES_MAX = 200;
    public const SUMMARY_LINES_PER_REQUEST = 2000;
    public const RPC_CALLS_PER_REQUEST = 20;
    public const RPC_EVAL_LINES_PER_REQUEST = 2000;
    public const SHEETS_PER_OWNER_MAX = 50;
    public const TASK_SOURCES_MAX = 200;
    public const TITLE_MAX_CHARS = 191;
    public const BODY_MAX_BYTES = 131072;
}
