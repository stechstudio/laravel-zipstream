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
        $secret = Handoff::secret();
        $verified = Signature::verify(
            $secret,
            $request->header(Signature::TIMESTAMP_HEADER),
            $request->header(Signature::SIGNATURE_HEADER),
            $request->getContent()
        );

        abort_unless($verified && $secret !== '', 401);

        return $next($request);
    }
}
