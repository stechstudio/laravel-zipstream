<?php

namespace STS\ZipStream\Handoff;

use Psr\Http\Message\ResponseInterface;
use STS\ZipStream\Exceptions\HandoffRefusedException;

trait ParsesReplies
{
    /**
     * The ticket from a 201 reply, or a refusal for anything else.
     */
    protected function ticket(ResponseInterface $response): Ticket
    {
        $status = $response->getStatusCode();
        $reply = json_decode((string) $response->getBody(), true);

        if ($status !== 201 || !is_array($reply) || !isset($reply['id'], $reply['size'], $reply['sizes'])) {
            throw new HandoffRefusedException(
                $status,
                is_array($reply) ? ($reply['error'] ?? null) : null,
                is_array($reply) ? ($reply['message'] ?? '') : substr((string) $response->getBody(), 0, 200),
                is_array($reply) && is_int($reply['size'] ?? null) ? $reply['size'] : null
            );
        }

        return new Ticket($reply['id'], $reply['size'], $reply['sizes'], $reply['cache'] ?? null);
    }
}
