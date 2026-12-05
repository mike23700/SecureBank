<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\UpdatePasswordRequest;
use App\Http\Requests\Api\V1\UpdateProfileRequest;
use App\Http\Resources\Api\V1\ProfileResource;
use App\Http\Resources\Api\V1\UserResource;
use App\Models\Profile;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class MeController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $profile = $user->profile ?? new Profile(['locale' => 'fr']);

        return response()->json([
            'user' => (new UserResource($user))->withRole()->resolve($request),
            'profile' => (new ProfileResource($profile))->resolve($request),
        ]);
    }

    public function updateProfile(UpdateProfileRequest $request): JsonResponse
    {
        $user = $request->user();
        $profile = $user->profile ?? new Profile;
        $profile->fill($request->validated());
        $user->profile()->save($profile);

        return response()->json(['profile' => (new ProfileResource($profile->refresh()))->resolve($request)]);
    }

    public function updatePassword(UpdatePasswordRequest $request): Response
    {
        $user = $request->user();

        if (! Hash::check($request->validated('current_password'), $user->password)) {
            throw ValidationException::withMessages(['current_password' => [__('Le mot de passe actuel est incorrect.')]]);
        }

        $new = $request->validated('password');

        DB::transaction(function () use ($user, $new, $request) {
            $user->forceFill(['password' => $new])->save();
            $this->audit->record('auth.password_changed', $user->id, 'user', $user->id, [], $request);
        });

        // Invalide les autres sessions (le hash du mot de passe est verifie par AuthenticateSession)
        // et renouvelle l'identifiant de la session courante.
        if ($request->hasSession()) {
            Auth::guard('web')->setUser($user);
            Auth::guard('web')->logoutOtherDevices($new);
            $request->session()->regenerate();
        }

        return response()->noContent();
    }
}
