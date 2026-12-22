<?php

// a function whose body is in another file than its callers
function logtideTestThrowElsewhere(): never
{
    throw new \RuntimeException('thrown in another file');
}
