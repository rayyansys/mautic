<?php

namespace Mautic\LeadBundle\Form\Type;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Form\DataTransformer\IdToEntityModelTransformer;
use Mautic\CoreBundle\Form\Type\FormButtonsType;
use Mautic\CoreBundle\Form\Type\YesNoButtonGroupType;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Form\Type\UserListType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @extends AbstractType<mixed>
 */
final class LeadImportFieldType extends AbstractType
{
    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $choices = [];
        foreach ($options['all_fields'] as $optionGroup => $fields) {
            $choices[$optionGroup] = array_flip($fields);
        }

        $matched = [];
        foreach ($options['import_fields'] as $field => $label) {
            $default = $this->getDefaultValue($field, $options['import_fields'], $options['all_fields']);
            // A field can be matched by one column only; later columns are left for the user.
            if (null !== $default && isset($matched[$default])) {
                $default = null;
            }
            if (null !== $default) {
                $matched[$default] = true;
            }

            $builder->add(
                $field,
                ChoiceType::class,
                [
                    'choices'    => $choices,
                    'label'      => $label,
                    'required'   => false,
                    'label_attr' => ['class' => 'control-label'],
                    'attr'       => ['class' => 'form-control'],
                    'data'       => $default,
                ]
            );
        }

        $transformer = new IdToEntityModelTransformer($this->entityManager, User::class);

        $builder->add(
            $builder->create(
                'owner',
                UserListType::class,
                [
                    'label'      => 'mautic.lead.lead.field.owner',
                    'label_attr' => ['class' => 'control-label'],
                    'attr'       => [
                        'class' => 'form-control',
                    ],
                    'required' => false,
                    'multiple' => false,
                ]
            )
                ->addModelTransformer($transformer)
        );

        if ('lead' === $options['object']) {
            $builder->add(
                $builder->create(
                    'list',
                    LeadListType::class,
                    [
                        'label'      => 'mautic.lead.lead.field.list',
                        'label_attr' => ['class' => 'control-label'],
                        'attr'       => [
                            'class' => 'form-control',
                        ],
                        'required' => false,
                        'multiple' => false,
                    ]
                )
            );

            $builder->add(
                'tags',
                TagType::class,
                [
                    'label'      => 'mautic.lead.tags',
                    'required'   => false,
                    'label_attr' => ['class' => 'control-label'],
                    'attr'       => [
                        'class'                => 'form-control',
                        'data-placeholder'     => $this->translator->trans('mautic.lead.tags.select_or_create'),
                        'data-no-results-text' => $this->translator->trans('mautic.lead.tags.enter_to_create'),
                        'data-allow-add'       => 'true',
                        'onchange'             => 'Mautic.createLeadTag(this)',
                    ],
                ]
            );
        }

        if (in_array($options['object'], ['lead', 'company'])) {
            $builder->add(
                'skip_if_exists',
                YesNoButtonGroupType::class,
                [
                    'label'      => 'mautic.lead.import.skip_if_exists',
                    'label_attr' => ['class' => 'control-label'],
                    'attr'       => ['class' => 'form-control'],
                    'required'   => false,
                    'data'       => false,
                ]
            );

            $createNewLabel = 'lead' === $options['object']
                ? 'mautic.lead.import.create_new'
                : 'mautic.company.import.create_new';

            $builder->add(
                'create_new',
                YesNoButtonGroupType::class,
                [
                    'label'      => $createNewLabel,
                    'label_attr' => ['class' => 'control-label'],
                    'attr'       => ['class' => 'form-control'],
                    'required'   => false,
                    'data'       => true,
                ]
            );
        }

        $buttons = ['cancel_icon' => 'ri-close-line'];

        if (empty($options['line_count_limit'])) {
            $buttons = array_merge(
                $buttons,
                [
                    'apply_text'  => 'mautic.lead.import.in.background',
                    'apply_class' => 'btn btn-secondary',
                    'apply_icon'  => 'ri-history-line',
                    'save_text'   => 'mautic.lead.import.start',
                    'save_class'  => 'btn btn-secondary',
                    'save_icon'   => 'ri-import-line',
                ]
            );
        } else {
            $buttons = array_merge(
                $buttons,
                [
                    'apply_text' => false,
                    'save_text'  => 'mautic.lead.import',
                    'save_class' => 'btn btn-primary',
                    'save_icon'  => 'ri-import-line',
                ]
            );
        }

        $builder->add('buttons', FormButtonsType::class, $buttons);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired(['all_fields', 'import_fields', 'object']);
        $resolver->setDefaults([
            'line_count_limit'  => 0,
            'validation_groups' => [
                User::class,
                'determineValidationGroups',
            ],
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'lead_field_import';
    }

    /**
     * Picks the field a column is matched to before the user changes anything.
     *
     * A header that is a field alias is matched to that field, as before. Otherwise the header is
     * compared with the alias and the label of the object's own fields (the first group), ignoring
     * case, spaces and punctuation, so "First Name", "first_name" and "FIRSTNAME" all match firstname.
     *
     * @param string                               $fieldName
     * @param array<string, string>                $importFields column field name => header
     * @param array<string, array<string, string>> $allFields    group => [alias => label]
     *
     * @return string|null
     */
    public function getDefaultValue($fieldName, array $importFields, array $allFields = [])
    {
        $header = $importFields[$fieldName] ?? null;
        if (null === $header) {
            return null;
        }

        foreach ($allFields as $fields) {
            if (array_key_exists($header, $fields)) {
                return $header;
            }
        }

        $ownFields = reset($allFields);
        if (!is_array($ownFields)) {
            // Without the field list, keep the old behaviour of offering the header itself.
            return [] === $allFields ? $header : null;
        }

        $wanted = $this->normalize($header);
        if ('' === $wanted) {
            return null;
        }

        foreach ($ownFields as $alias => $label) {
            if ($this->normalize((string) $alias) === $wanted) {
                return (string) $alias;
            }
        }

        foreach ($ownFields as $alias => $label) {
            if ($this->normalize($this->translator->trans((string) $label)) === $wanted) {
                return (string) $alias;
            }
        }

        return null;
    }

    private function normalize(string $text): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower($text));
    }
}
