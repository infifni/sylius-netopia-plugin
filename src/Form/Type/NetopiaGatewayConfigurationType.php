<?php

declare(strict_types=1);

namespace Infifni\SyliusNetopiaPlugin\Form\Type;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;

/**
 * All fields are optional: anything left empty falls back to the plugin
 * config, which itself defaults to the NETOPIA_* environment variables.
 */
final class NetopiaGatewayConfigurationType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('pos_signature', TextType::class, [
                'label' => 'infifni_sylius_netopia.ui.pos_signature',
                'help' => 'infifni_sylius_netopia.ui.env_fallback_help',
                'required' => false,
                'empty_data' => '',
            ])
            ->add('api_key', TextType::class, [
                'label' => 'infifni_sylius_netopia.ui.api_key',
                'help' => 'infifni_sylius_netopia.ui.env_fallback_help',
                'required' => false,
                'empty_data' => '',
            ])
            ->add('public_key', TextareaType::class, [
                'label' => 'infifni_sylius_netopia.ui.public_key',
                'help' => 'infifni_sylius_netopia.ui.public_key_help',
                'required' => false,
                'empty_data' => '',
                'attr' => ['rows' => 4],
            ])
            ->add('private_key', TextareaType::class, [
                'label' => 'infifni_sylius_netopia.ui.private_key',
                'help' => 'infifni_sylius_netopia.ui.private_key_help',
                'required' => false,
                'empty_data' => '',
                'attr' => ['rows' => 4],
            ])
            ->add('is_live', ChoiceType::class, [
                'label' => 'infifni_sylius_netopia.ui.environment',
                'choices' => [
                    'infifni_sylius_netopia.ui.environment_from_env' => null,
                    'infifni_sylius_netopia.ui.environment_sandbox' => false,
                    'infifni_sylius_netopia.ui.environment_live' => true,
                ],
                'required' => false,
                'placeholder' => false,
            ])
        ;
    }
}
