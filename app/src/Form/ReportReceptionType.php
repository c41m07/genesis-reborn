<?php

declare(strict_types=1);

namespace App\Form;

use App\Service\Report\ReportReception;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;

final class ReportReceptionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        foreach (ReportReception::LABELS as $category => $label) {
            $builder->add($category, ChoiceType::class, [
                'label' => $label,
                'choices' => ReportReception::CHOICES,
                'empty_data' => ReportReception::NORMAL,
                'invalid_message' => 'Choisissez Normal, Silencieux ou Classé.',
            ]);
        }
    }
}
