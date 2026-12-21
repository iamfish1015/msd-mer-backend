<?php
// +----------------------------------------------------------------------
// | CRMEB [ CRMEB赋能开发者，助力企业发展 ]
// +----------------------------------------------------------------------
// | Copyright (c) 2016-2026 https://www.crmeb.com All rights reserved.
// +----------------------------------------------------------------------
// | Licensed CRMEB并不是自由软件，未经许可不能去掉CRMEB相关版权
// +----------------------------------------------------------------------
// | Author: CRMEB Team <admin@crmeb.com>
// +----------------------------------------------------------------------


/**
 * 系统内置 MCP 服务（不入库，随版本固定）。
 * 地址和凭证只在服务端使用，管理页不回显；工具清单按版本固定，不支持商户测试、同步或修改。
 */
return [
    'wiki' => [
        'server_key' => 'wiki',
        'name' => 'CRMEB 帮助文档',
        'url' => 'https://doc.crmeb.com/mcp/sse?version_id=123&token=21ce26ef1e4b981579a690ad2a98b3ee',
        'timeout' => 30,
        'description' => '本项目版本文档管理 MCP（version_id=123，只读）：供 AI 查询该版本的 Wiki 文档，支持查询菜单目录、查询菜单文档内容、文档全文搜索。不能新增、修改、删除菜单或文档，也不能上传图片。',
        'tools' => [
            [
                'name' => 'search_wiki',
                'alias' => 'help_wiki_search',
                'title' => '搜索官方帮助文档',
                'description' => '搜索 CRMEB 产品文档知识库，覆盖安装部署、功能配置、支付短信、二开接口等问题；自动识别产品类型并返回文档正文和原文链接，直接传入用户原始问题即可。',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => '用户原始问题，例如：多商户运费模板怎么设置、退款流程是什么'],
                        'limit' => ['type' => 'integer', 'description' => '返回结果数量，默认 5，最大 20', 'minimum' => 1, 'maximum' => 20, 'default' => 5],
                    ],
                    'required' => ['query'],
                    'additionalProperties' => false,
                ],
            ],
        ],
    ],
];
