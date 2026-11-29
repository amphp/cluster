<?php declare(strict_types=1);

namespace Amp\Cluster\Test;

use Amp\Cluster\Cluster;

Cluster::getChannel()->send('started');

Cluster::awaitTermination();

// Exit without returning to the cluster runner, so the worker dies while the watcher waits for it to shut down.
exit(1);
