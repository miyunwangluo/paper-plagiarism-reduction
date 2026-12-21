<?php
declare(strict_types=1);

namespace app\service\payment;

interface PaymentProviderInterface
{
    public function create(array $config, array $order, array $context): array;

    public function verifyNotification(array $headers, string $rawBody, array $form): array;

    public function query(array $config, array $order): ?array;
}
