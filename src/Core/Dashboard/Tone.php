<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Dashboard;

/** Semantic tone of an indicator (`$defs/tone`); the renderer maps it to its palette. */
enum Tone: string
{
    case Success = 'success';
    case Danger = 'danger';
    case Warning = 'warning';
    case Neutral = 'neutral';
    case Info = 'info';
}
