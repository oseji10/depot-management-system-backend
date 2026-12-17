<?php

namespace App\Support\Tenancy;

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use LogicException;

/**
 * A record was about to be saved into a branch other than the one picked in the switcher. It is refused, because the
 * person would not be able to see what they had just saved, and the branch's figures would be wrong.
 *
 * It says so in plain words instead of failing as a server error: on some hosts a server error never reaches the
 * browser at all (the error page carries no CORS headers), and the page only reports that it could not reach the server.
 */
class CrossBranchWrite extends LogicException
{
    public function __construct(private string $record, private ?int $wanted, private ?int $picked)
    {
        parent::__construct("Cross-branch write blocked on {$record}: branch ".($wanted ?? 'none')." while ".($picked ?? 'none').' is picked.');
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => 'This belongs to another branch, so nothing was saved. Pick that branch (or All branches) at the top of the page and try again.',
            'branch_id' => $this->wanted,
            'picked_branch_id' => $this->picked,
        ], 422);
    }
}
