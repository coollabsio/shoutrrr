<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Http\Requests\PostingSchedule\UpdatePostingScheduleRequest;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Models\PostingSchedule;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;

#[Description('Replace the weekly posting slots that queue-post-tool fills. Send the full list every time: slots you leave out are removed, an empty list clears the schedule. Times are in the schedule timezone (see get-posting-schedule-tool). Needs a workspace admin.')]
class UpdatePostingScheduleTool extends WorkspaceTool
{
    public function handle(Request $request): Response
    {
        $workspaceId = $this->bindWorkspace($request);
        if ($workspaceId === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        /** @var User $user */
        $user = $request->user();
        if (! $user->hasAllPermissions(['workspace.settings.manage'], $workspaceId)) {
            return Response::error('You do not have permission to perform this action in this workspace.');
        }

        $rules = (new UpdatePostingScheduleRequest)->rules();
        $validated = $request->validate([...$rules, 'slots' => ['present', ...$rules['slots']]]);
        PostingSchedule::replaceSlots($workspaceId, $validated['slots']);

        return (new GetPostingScheduleTool)->handle($request);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'slots' => $schema->array()->items($schema->object([
                'weekday' => $schema->integer()->min(0)->max(6)->description('0 = Sunday … 6 = Saturday.')->required(),
                'hour' => $schema->integer()->min(0)->max(23)->required(),
                'minute' => $schema->integer()->min(0)->max(59),
            ]))->description('Every weekly slot, e.g. [{"weekday":1,"hour":9,"minute":30}].')->required(),
        ];
    }
}
