<?php

namespace Odkey\Laravel\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Odkey\Laravel\Exceptions\AccessBlocked;
use Odkey\Laravel\Exceptions\ApprovalDenied;
use Odkey\Laravel\Models\OdkeyDevice;
use Odkey\Laravel\Odkey;

/**
 * JSON endpoints for the devices screen and for watching an approval.
 * Odkey is injected per method: `route:list` builds controllers, and Odkey needs the APP_KEY.
 */
class OdkeyController extends Controller
{
    public function devices(Request $request, Odkey $odkey): JsonResponse
    {
        return response()->json(['devices' => $odkey->devices($request->user())->map(fn (OdkeyDevice $d) => [
            'id' => $d->id, 'name' => $d->name, 'short_code' => $d->short_code, 'linked_at' => $d->linked_at->toIso8601ZuluString(),
        ])]);
    }

    /** Can the signed-in person link a phone now? `pending` means asking again in a few seconds. */
    public function person(Request $request, Odkey $odkey): JsonResponse
    {
        try {
            $odkey->ensureCanLink($request->user());
        } catch (AccessBlocked $e) {
            return response()->json(['ready' => false, 'reason' => $e->reason, 'message' => __($e->getMessage())]);
        }

        return response()->json(['ready' => true]);
    }

    public function startLink(Request $request, Odkey $odkey): JsonResponse
    {
        try {
            return response()->json($odkey->startLink($request->user())->toArray());
        } catch (ApprovalDenied $e) {
            return response()->json(['error' => 'odkey_approval_denied', 'approval' => $e->approval->toPublicArray()], 403);
        }
    }

    public function link(Request $request, Odkey $odkey, string $code): JsonResponse
    {
        $device = $odkey->completeLink($request->user(), $code);

        return response()->json(['linked' => $device !== null, 'device' => $device === null ? null : [
            'id' => $device->id, 'name' => $device->name, 'short_code' => $device->short_code,
        ]]);
    }

    public function unlink(Request $request, Odkey $odkey, int $device): JsonResponse
    {
        $model = OdkeyDevice::active()->findOrFail($device);

        try {
            $odkey->unlink($request->user(), $model);
        } catch (ApprovalDenied $e) {
            return response()->json(['error' => 'odkey_approval_denied', 'approval' => $e->approval->toPublicArray()], 403);
        }

        return response()->json(['removed' => true]);
    }

    public function approval(Request $request, Odkey $odkey, string $id): JsonResponse
    {
        $approval = $odkey->find($request->user(), $id) ?? abort(404);

        return response()->json($odkey->refresh($approval)->toPublicArray());
    }
}
