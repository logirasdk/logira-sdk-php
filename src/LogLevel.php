<?php

declare(strict_types=1);

namespace Logira;

enum LogLevel: string
{
    case Info  = 'info';
    case Warn  = 'warn';
    case Error = 'error';
    case Debug = 'debug';
}
