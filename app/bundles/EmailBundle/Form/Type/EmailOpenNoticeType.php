<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Form\Type;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Sendly : aucun champ, seulement un avertissement dans l'étape « Emails
 * ouverts » d'une campagne quand des contacts ne sont pas suivis.
 *
 * @extends AbstractType<mixed>
 */
class EmailOpenNoticeType extends AbstractType
{
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired('notice');
        $resolver->setAllowedTypes('notice', 'string');
    }

    public function buildView(FormView $view, FormInterface $form, array $options): void
    {
        $view->vars['notice'] = $options['notice'];
    }

    public function getBlockPrefix(): string
    {
        return 'email_open_notice';
    }
}
