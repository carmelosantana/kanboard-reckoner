<?php

namespace Kanboard\Plugin\Reckoner\Model;

interface Clock
{
    public function today(): \DateTimeImmutable;
}
