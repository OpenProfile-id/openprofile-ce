<?php

declare(strict_types=1);

namespace App\Form;

use App\Form\Model\PersonalProfileData;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class PersonalProfileType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('firstName', TextType::class, ['required' => false, 'empty_data' => '', 'attr' => ['autocomplete' => 'given-name', 'maxlength' => 100]])
            ->add('lastName', TextType::class, ['required' => false, 'empty_data' => '', 'attr' => ['autocomplete' => 'family-name', 'maxlength' => 100]])
            ->add('handle', TextType::class, ['attr' => ['autocomplete' => 'username', 'maxlength' => 30]]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => PersonalProfileData::class, 'csrf_token_id' => 'personal_profile_create']);
    }
}
