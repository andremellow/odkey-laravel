<?php

namespace Odkey\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Odkey\Laravel\Exceptions\ApprovalDenied;
use Odkey\Laravel\Exceptions\NoDeviceLinked;
use Odkey\Laravel\Odkey;
use Symfony\Component\HttpFoundation\Response;

/**
 * `->middleware('odkey.approve:projects.delete,once,300')`
 *
 * The request runs only after the signed-in person's iPhone approved this action with this data
 * (route parameters and input, without the CSRF token). Until then: 428 with the approval to watch.
 */
class RequireApproval
{
    public function __construct(private readonly Odkey $odkey) {}

    public function handle(Request $request, Closure $next, string $action, ?string $policy = null, ?string $ttl = null): Response
    {
        $user = $request->user() ?? abort(401);

        $payload = [
            'route' => $request->route()?->parameters() ?? [],
            'input' => $request->except(['_token', '_method']),
        ];

        try {
            $this->odkey->authorize($user, $action, $payload, $request->method().' '.$request->path(), $policy, $ttl === null ? null : (int) $ttl);
        } catch (ApprovalDenied $e) {
            return response()->json(['error' => 'odkey_approval_denied', 'approval' => $e->approval->toPublicArray()], 403);
        } catch (NoDeviceLinked) {
            return response()->json(['error' => 'odkey_no_device'], 403);
        }

        return $next($request);
    }
}
