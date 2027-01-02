<?php

namespace App\Domains\Social\Services;

enum PlatformDispatch
{
    case Accepted;
    case Locked;
    case Failed;
}
