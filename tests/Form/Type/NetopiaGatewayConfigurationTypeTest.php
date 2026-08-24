<?php

declare(strict_types=1);

namespace Tests\Infifni\SyliusNetopiaPlugin\Form\Type;

use Infifni\SyliusNetopiaPlugin\Form\Type\NetopiaGatewayConfigurationType;
use Symfony\Component\Form\Test\TypeTestCase;

final class NetopiaGatewayConfigurationTypeTest extends TypeTestCase
{
    public function testHasAllCredentialFields(): void
    {
        $form = $this->factory->create(NetopiaGatewayConfigurationType::class);

        foreach (['pos_signature', 'api_key', 'public_key', 'private_key', 'is_live'] as $field) {
            self::assertTrue($form->has($field), sprintf('Missing form field "%s".', $field));
        }
    }

    public function testSubmitFullConfiguration(): void
    {
        $form = $this->factory->create(NetopiaGatewayConfigurationType::class);

        // The is_live choices (null/false/true) are not stringable as unique
        // values, so ChoiceType assigns incremental view values: '0' = from
        // env, '1' = sandbox, '2' = live.
        $form->submit([
            'pos_signature' => 'MY-POS',
            'api_key' => 'my-key',
            'public_key' => '-----BEGIN PUBLIC KEY-----',
            'private_key' => 'pk',
            'is_live' => '2',
        ]);

        self::assertTrue($form->isSynchronized());
        $data = $form->getData();
        self::assertSame('MY-POS', $data['pos_signature']);
        self::assertSame('my-key', $data['api_key']);
        self::assertSame('-----BEGIN PUBLIC KEY-----', $data['public_key']);
        self::assertSame('pk', $data['private_key']);
        self::assertTrue($data['is_live']);
    }

    public function testEmptySubmissionFallsBackToEmptyStringsAndEnvEnvironment(): void
    {
        $form = $this->factory->create(NetopiaGatewayConfigurationType::class);

        $form->submit([]);

        self::assertTrue($form->isSynchronized());
        $data = $form->getData();
        // Empty strings (not null) so the gateway factory's env fallback kicks in.
        self::assertSame('', $data['pos_signature']);
        self::assertSame('', $data['api_key']);
        self::assertSame('', $data['public_key']);
        self::assertSame('', $data['private_key']);
        // null = "use the NETOPIA_LIVE env var".
        self::assertNull($data['is_live']);
    }

    public function testSandboxChoiceSubmitsAsFalse(): void
    {
        $form = $this->factory->create(NetopiaGatewayConfigurationType::class);

        $form->submit(['is_live' => '1']);

        self::assertFalse($form->getData()['is_live']);
    }

    public function testEnvironmentChoiceViewValuesAreStable(): void
    {
        $view = $this->factory->create(NetopiaGatewayConfigurationType::class)->createView();

        $choices = [];
        foreach ($view['is_live']->vars['choices'] as $choice) {
            $choices[$choice->value] = $choice->data;
        }

        self::assertSame(['0' => null, '1' => false, '2' => true], $choices);
    }
}
