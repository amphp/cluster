<?php declare(strict_types=1);

namespace Amp\Cluster\Test;

use Amp\Cluster\Cluster;
use function Amp\delay;

Cluster::getChannel()->send('Active');

Cluster::awaitTermination();

// Drains for longer than the ping timeout: pings are no longer answered after termination is requested.
delay(3);

Cluster::getChannel()->send('Drained');
