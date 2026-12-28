<?php

namespace App\Http\Controllers;

use App\Actions\PublicContact\SubmitContactMessageAction;
use App\Data\PublicContact\ContactSubmissionData;
use App\Http\Requests\PublicContact\StoreContactSubmissionRequest;
use Illuminate\Http\JsonResponse;

class PublicContactController extends Controller
{
    public function store(
        StoreContactSubmissionRequest $request,
        SubmitContactMessageAction $action,
    ): JsonResponse {
        $result = $action->execute(ContactSubmissionData::fromRequest($request));

        return response()->json([
            'reference' => $result['reference'],
            'message' => $result['message'],
        ], 201);
    }
}
