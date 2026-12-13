<?php
declare(strict_types=1);

namespace Faoxima\Handlers;

use Faoxima\ApiError;
use Faoxima\Context;
use Faoxima\Response;

/** GET /plans (capability: plans). Plans are defined in config.php. */
final class Plans
{
    public function __construct(private Context $c)
    {
    }

    public function handle(): Response
    {
        if (!$this->c->has('plans')) {
            throw new ApiError(422, 'unsupported_capability', 'plans is not supported');
        }
        $plans = [];
        foreach ($this->c->plans() as $id => $plan) {
            if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\-]{0,127}$/', $id)) {
                continue;
            }
            $item = [
                'id' => $id,
                'name' => mb_substr((string)($plan['name'] ?? $id), 0, 80),
                'protocols' => ['wireguard'],
            ];
            if (isset($plan['capabilities']) && is_array($plan['capabilities'])) {
                $item['capabilities'] = array_values(array_filter(
                    $this->c->capabilities(),
                    static fn (string $cap): bool => Context::planAllows($plan, $cap)
                ));
            }
            $plans[] = $item;
            if (count($plans) >= 100) {
                break;
            }
        }
        return Response::json(200, ['plans' => $plans]);
    }
}
