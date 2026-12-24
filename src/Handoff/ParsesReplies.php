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
            // Something in front of the server, such as nginx, can answer in its own format.
            $error = is_string($reply['error'] ?? null) ? $reply['error'] : null;
            $message = is_string($reply['message'] ?? null) ? $reply['message'] : null;

            throw new HandoffRefusedException(
                $status,
                $error ?? ($status === 413 ? 'too_large' : null),
                $message ?? substr((string) $response->getBody(), 0, 200),
                is_array($reply) && is_int($reply['size'] ?? null) ? $reply['size'] : null
            );
        }

        return new Ticket($reply['id'], $reply['size'], $reply['sizes'], $reply['cache'] ?? null);
    }
}
