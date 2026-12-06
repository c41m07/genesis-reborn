<?php
namespace App\Form;
use App\Service\Fleet\FleetService;
use Symfony\Component\Validator\Constraints\Range;
use App\Validator\DTO\PreferencesData;
use Symfony\Component\Form\{AbstractType,FormBuilderInterface,FormEvent,FormEvents};
use Symfony\Component\Form\Extension\Core\Type\{CheckboxType,ChoiceType,IntegerType};
use Symfony\Component\OptionsResolver\OptionsResolver;
final class PreferencesType extends AbstractType
{
    public function buildForm(FormBuilderInterface $b,array $options):void
    {
        $zones=\DateTimeZone::listIdentifiers();$choices=[];foreach($zones as $zone)$choices[$zone]=$zone;
        $b->add('theme',ChoiceType::class,['label'=>'Thème de l’interface','choices'=>['Sombre — recommandé'=>'dark','Clair'=>'light'],'empty_data'=>'dark'])
          ->add('timezone',ChoiceType::class,['label'=>'Fuseau horaire de l’horloge','choices'=>$choices,'attr'=>['autocomplete'=>'off']])
          ->add('galaxySpySpeed',ChoiceType::class,['label'=>'Vitesse par défaut pour l’espionnage depuis la galaxie','choices'=>$this->speedChoices(),'empty_data'=>'1'])
          ->add('galaxySpyQuantity', IntegerType::class, [
              'label' => 'Nombre de sondes par défaut',
              'empty_data' => '0',
              'attr' => ['min' => 1, 'max' => FleetService::QUICK_SPY_LIMIT, 'step' => 1],
              'constraints' => [new Range(min: 1, max: FleetService::QUICK_SPY_LIMIT, notInRangeMessage: 'Choisissez entre {{ min }} et {{ max }} sondes.')],
              'invalid_message' => 'Saisissez un nombre entier de sondes.',
              'help' => 'Les sondes sont sélectionnées du rang le plus bas au plus élevé, selon le stock disponible. Vous pouvez ajuster les quantités avant chaque envoi.',
          ])
          ->add('galaxyColonizeSpeed',ChoiceType::class,['label'=>'Vitesse par défaut pour la colonisation depuis la galaxie','choices'=>$this->speedChoices(),'empty_data'=>'1'])
          ->add('transportReception',ChoiceType::class,['label'=>'Accepter les ressources envoyées par','empty_data'=>'allies','choices'=>['Tout le monde'=>'all','Mes alliés uniquement'=>'allies','Personne'=>'none'],'help'=>'Vos propres colonies restent autorisées. Le réglage est vérifié au départ et à l’arrivée.'])
          ->add('reducedMotion',CheckboxType::class,['label'=>'Réduire les animations de l’interface','required'=>false])
          ->add('realtimeNotifications',CheckboxType::class,['label'=>'Afficher les alertes de jeu en temps réel','required'=>false])
          ->add('reportReception', ReportReceptionType::class)
          ->add('showLockedItems',CheckboxType::class,['label'=>'Afficher les bâtiments, technologies, vaisseaux et défenses verrouillés','required'=>false]);
        $b->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event): void {
            $submitted = $event->getData();
            if (!is_array($submitted)) {
                return;
            }
            if (!array_key_exists('galaxySpyQuantity', $submitted)) {
                $submitted['galaxySpyQuantity'] = (string) $event->getForm()->getData()->galaxySpyQuantity;
            }
            if (!array_key_exists('reportReception', $submitted)) {
                // Une version de la page ouverte avant le déploiement ne doit pas écraser ces choix.
                $submitted['reportReception'] = $event->getForm()->getData()->reportReception;
            }
            $event->setData($submitted);
        });
    }
    private function speedChoices(): array
    {
        $choices = [];
        for ($percent = 10; $percent <= 100; $percent += 10) {
            $choices[$percent.' %'] = $percent / 100;
        }
        return $choices;
    }

    public function configureOptions(OptionsResolver $r):void{$r->setDefaults(['data_class'=>PreferencesData::class]);}
}
