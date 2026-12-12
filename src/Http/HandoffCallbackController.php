<?php

namespace STS\ZipStream\Http;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use STS\ZipStream\Handoff\Handoff;
use STS\ZipStream\Handoff\Snapshot;

class HandoffCallbackController
{
    public function __invoke(Request $request): Response
    {
        $data = $request->validate([
            'id' => ['required', 'string'],
            'status' => ['required', 'in:completed,failed,cancelled'],
            'bytes' => ['required', 'integer'],
            'error' => ['nullable', 'string'],
            'cache' => ['nullable', 'array'],
            'cache.status' => ['required_with:cache', 'in:completed,failed'],
            'cache.error' => ['nullable', 'string'],
        ]);

        // A repeated callback finds no snapshot and does nothing.
        if ($builder = Snapshot::pull($data['id'])) {
            Handoff::complete($builder, $data['id'], $data['status'], $data['bytes'], $data['error'] ?? null, $data['cache'] ?? null);
        }

        return response()->noContent();
    }
}
