<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Studeo\Identity\Actions\ShowTwoFactorAction;

/**
 * The set-up of the two-factor authentication of the signed-in user: the QR code and the secret key, while the secret is not confirmed. An account with no
 * secret, or with a confirmed one, gets an empty list for the QR code and 404 for the key (the key and the code are not given again after the confirmation).
 */
final class TwoFactorSetupController
{
    public function qrCode(Request $request, ShowTwoFactorAction $show): JsonResponse
    {
        $data = $show(...$this->actors($request));

        return response()->json($data->qrCodeSvg === null ? [] : ['svg' => $data->qrCodeSvg, 'url' => $data->qrCodeUrl]);
    }

    public function secretKey(Request $request, ShowTwoFactorAction $show): JsonResponse
    {
        $data = $show(...$this->actors($request));

        if ($data->secretKey === null) {
            abort(404, $data->enabled ? 'The secret key is not shown again once two-factor authentication is confirmed.' : 'Two factor authentication has not been enabled.');
        }

        return response()->json(['secretKey' => $data->secretKey]);
    }

    /**
     * @return array{Model, Model}
     */
    private function actors(Request $request): array
    {
        $actor = $request->user() ?? throw new AuthenticationException;
        assert($actor instanceof Model);

        return [$actor, $actor];
    }
}
