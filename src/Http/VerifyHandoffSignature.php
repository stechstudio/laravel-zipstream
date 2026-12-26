<?php

namespace STS\ZipStream\Http;

use Closure;
use Illuminate\Http\Request;
use STS\ZipStream\Handoff\Handoff;
use STS\ZipStream\Handoff\Signature;

class VerifyHandoffSignature
{
    public function handle(Request $request, Closure $next)
    {
        foreach (Handoff::secrets() as $secret) {
            if (Signature::verify(
                $secret,
                $request->header(Signature::TIMESTAMP_HEADER),
                $request->header(Signature::SIGNATURE_HEADER),
                $request->getContent()
            )) {
                return $next($request);
            }
        }

        abort(401);
    }
}
