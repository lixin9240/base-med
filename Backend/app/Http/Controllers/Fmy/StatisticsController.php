<?php

namespace App\Http\Controllers\Fmy;

use App\Http\Controllers\Controller;
use App\Http\Requests\Fmy\AnsweredEntryRequest;
use App\Services\Gyz\StatisticsService;
use Illuminate\Http\JsonResponse;

/**
 * 用户端统计控制器（只返回公开统计，不暴露管理端数据）
 */
class StatisticsController extends Controller
{
    public function __construct(
        private readonly StatisticsService $statisticsService
    ) {
    }

    /**
     * 进入答题页人数（公开；传 video_id 时按视频返回展示人数）
     */
    public function answeredEntry(AnsweredEntryRequest $request): JsonResponse
    {
        $videoId = $request->validated('video_id');

        return $this->success([
            'answer_entry_total' => $this->statisticsService->videoEntryPeopleTotal(
                $videoId !== null ? (int) $videoId : null,
                $request->validated('dr_id')
            ),
        ]);
    }
}
