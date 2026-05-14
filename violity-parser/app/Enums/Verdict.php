<?php

namespace App\Enums;

enum Verdict: string
{
    case Platinum = 'PLATINUM';
    case Good = 'GOOD';
    case Ok = 'OK';
    case Pass = 'PASS';
    case Skip = 'SKIP';
    case Unknown = 'UNKNOWN';
    case Error = 'ERROR';
}
