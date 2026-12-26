<?php

namespace ErnestDefoe\Federation\Tests\integration;

/**
 * Waits on this machine for one connection, in a process of its own. A request
 * to a host that doesn't exist arrives here only if it is really tied to the
 * address it was given: looked up a second time, it would go nowhere.
 */
class Listener
{
    public readonly int $port;

    /** @var resource */
    private $process;

    /** @var resource */
    private $output;

    public function __construct()
    {
        $code = '$s = stream_socket_server("tcp://127.0.0.1:0"); echo parse_url("tcp://".stream_socket_get_name($s, false), PHP_URL_PORT), "\n";'
            .'$c = @stream_socket_accept($s, 5); echo $c ? "hit" : "none", "\n";';
        $this->process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w']], $pipes);
        $this->output = $pipes[1];
        $this->port = (int) fgets($this->output);
    }

    /** Whether somebody connected. */
    public function wasReached(): bool
    {
        $reached = trim((string) fgets($this->output)) === 'hit';
        fclose($this->output);
        proc_close($this->process);

        return $reached;
    }
}
