<?php

declare(strict_types=1);

namespace App\Form;

use App\Form\Model\RegistrationData;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class RegistrationType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('handle', TextType::class, ['attr' => ['autocomplete' => 'username', 'maxlength' => 30]])
            ->add('email', EmailType::class, ['attr' => ['autocomplete' => 'email', 'maxlength' => 254]])
            ->add('plainPassword', PasswordType::class, ['attr' => ['autocomplete' => 'new-password', 'maxlength' => 128]]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => RegistrationData::class, 'csrf_token_id' => 'register']);
    }
}
