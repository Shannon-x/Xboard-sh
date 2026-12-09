<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Http\Resources\NodeResource;
use App\Models\User;
use App\Services\ServerService;
use App\Services\SubscribeSelection;
use App\Services\UserService;
use Illuminate\Http\Request;

class ServerController extends Controller
{
    public function fetch(Request $request)
    {
        $user = User::find($request->user()->id);
        $servers = [];
        $userService = new UserService();
        if ($userService->isAvailable($user)) {
            $servers = ServerService::getAvailableServers($user);
        }
        $eTag = sha1(json_encode(array_column($servers, 'cache_key')));
        if (strpos($request->header('If-None-Match', ''), $eTag) !== false ) {
            return response(null,304);
        }
        $data = NodeResource::collection($servers);
        return response([
            'data' => $data
        ])->header('ETag', "\"{$eTag}\"");
    }

    /**
     * 订阅里的节点选择：取消勾选的节点 id、自建分组。没动过时 excluded、groups 都是空的。
     */
    public function selection(Request $request)
    {
        return $this->success(SubscribeSelection::view(User::find($request->user()->id)));
    }

    /**
     * 整份保存。body: { excluded: [节点 id], groups: [{ name, auto, servers: [节点 id] }] }
     * 校验（至少留一个节点、组名规则）在 SubscribeSelection::save。
     */
    public function saveSelection(Request $request)
    {
        $request->validate([
            'excluded' => 'present|array|max:5000',
            'excluded.*' => 'integer|min:1',
            'groups' => 'present|array|max:' . SubscribeSelection::MAX_GROUPS,
            'groups.*' => 'array',
            'groups.*.name' => 'required|string|max:64',
            'groups.*.auto' => 'sometimes|boolean',
            'groups.*.servers' => 'present|array|max:5000',
            'groups.*.servers.*' => 'integer|min:1',
        ]);
        $user = User::find($request->user()->id);
        return $this->success(SubscribeSelection::save(
            $user,
            (array) $request->input('excluded', []),
            (array) $request->input('groups', []),
        ));
    }
}
