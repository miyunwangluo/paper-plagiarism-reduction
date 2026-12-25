<?php
declare(strict_types=1);

namespace Checks\Unit;

use app\controller\api\v1\ApiController;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use think\App;
use think\Response;

final class TokenResponseChecks extends TestCase
{
    private function successfulResponse(array $data, int $code = 200): Response
    {
        require_once dirname(__DIR__, 2) . '/vendor/topthink/framework/src/helper.php';
        $controller = new class(new App()) extends ApiController {
            public function respond(array $data, int $code): Response
            {
                return $this->success($data, 'ok', $code);
            }
        };
        return $controller->respond($data, $code);
    }

    #[Test]
    public function tokenResponsesPreventStorageAndKeepTheirPayload(): void
    {
        foreach ([[201, 'user'], [200, 'user'], [200, 'admin']] as [$code, $account]) {
            $data = ['access_token' => 'placeholder', 'token_type' => 'Bearer', $account => ['id' => 1]];
            $response = $this->successfulResponse($data, $code);
            self::assertSame('no-store', $response->getHeader('Cache-Control'));
            self::assertSame('no-cache', $response->getHeader('Pragma'));
            self::assertSame(['code' => $code, 'message' => 'ok', 'data' => $data], $response->getData());
        }
    }

    #[Test]
    public function ordinaryResponsesKeepTheirCachePolicy(): void
    {
        $response = $this->successfulResponse(['status' => 'ok']);
        self::assertNull($response->getHeader('Cache-Control'));
        self::assertNull($response->getHeader('Pragma'));
    }
}
