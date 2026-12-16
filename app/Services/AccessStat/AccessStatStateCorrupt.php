<?php

namespace App\Services\AccessStat;

/** 增量汇总存盘的状态缺了、坏了、对不上：这一天整天重算一次（见 AccessStatIncremental） */
final class AccessStatStateCorrupt extends \RuntimeException
{
}
