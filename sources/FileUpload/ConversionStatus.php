<?php

namespace Arris\Toolkit\FileUpload;

enum ConversionStatus: string
{
    case NOT_REQUESTED = 'not_requested';
    case APPLIED = 'applied';
    case DEFERRED = 'deferred';
    case FAILED = 'failed';
}
