<?php declare(strict_types=1);

namespace Amp\Cluster\Test;

use Amp\Cluster\Cluster;
use Amp\Cluster\ServerSocketPipeFactory;

Cluster::getChannel()->send('started');

// Send a value which is not a SocketAddress on the server socket request channel, so providing sockets fails.
$factory = Cluster::getServerSocketFactory();
$channel = (static fn () => $factory->channel)->bindTo(null, ServerSocketPipeFactory::class)();
$channel->send('malformed');

Cluster::awaitTermination();
