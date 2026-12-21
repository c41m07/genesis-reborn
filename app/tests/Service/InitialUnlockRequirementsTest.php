<?php
namespace App\Tests\Service;

use App\Service\Catalog\GameCatalog;
use App\Service\Requirement\RequirementChecker;
use PHPUnit\Framework\TestCase;

final class InitialUnlockRequirementsTest extends TestCase
{
    public function testAllRanksHaveFixedReachableRequirementsAndNoMilestones():void
    {
        $catalog=new GameCatalog(dirname(__DIR__,2).'/config/game');$checker=new RequirementChecker($catalog);
        $pending=[];$buildings=[];$tech=[];
        foreach(['buildings','technologies','ships','defenses'] as $group)foreach($catalog->all($group) as $slug=>$base){
            self::assertArrayNotHasKey('levels',$base);
            foreach(GameCatalog::availableTiers($base) as $tier){
                $requirements=$checker->forTier($base,$tier);
                foreach([1,2,3,6,10,25,80,120,200] as $level)self::assertSame($requirements,$checker->forTier($base,$tier,$level));
                foreach(['buildings','technologies'] as $kind)foreach($requirements[$kind]??[] as $r){
                    $rank = $r['tier'] ?? 'basic';
                    $parent = $catalog->withTier($catalog->get($kind, $r['slug']), $rank);
                    self::assertLessThanOrEqual($parent['effect']['tier_max_levels'][$rank]??$parent['max_level']??PHP_INT_MAX,$r['level'],"$group/$slug/$tier");
                }
                $pending[$group.':'.$slug.':'.$tier]=[$group,$slug,$tier,$catalog->withTier($base, $tier),$requirements];
            }
        }
        self::assertCount(157,$pending);
        do{
            $previous=count($pending);
            foreach($pending as $key=>[$group,$slug,$tier,$base,$requirements]){
                $unlocked = $checker->check($requirements, $buildings, $tech) === [];
                self::assertSame($unlocked, $checker->satisfied($checker->conditions($requirements), $buildings, $tech), $key);
                if (!$unlocked) continue;
                if($group==='buildings')$buildings[$slug][$tier]=$base['max_level']??200;
                if($group==='technologies')$tech[$slug][$tier]=$base['effect']['tier_max_levels'][$tier]??$base['max_level']??25;
                unset($pending[$key]);
            }
        }while($pending&&count($pending)<$previous);
        self::assertSame([],array_keys($pending),'Chaque rang doit être atteignable depuis les éléments de départ, sans dépendance circulaire.');
    }

    public function testHistoricalNumericLevelsNeverSatisfyAnAdvancedRank():void
    {
        $catalog=new GameCatalog(dirname(__DIR__,2).'/config/game');$checker=new RequirementChecker($catalog);
        $requirements=['technologies'=>[['slug'=>'naval_engineering','tier'=>'intermediate','level'=>1]]];
        self::assertNotEmpty($checker->check($requirements,[],['naval_engineering'=>25]));
        self::assertSame([],$checker->check($requirements,[],['naval_engineering'=>['intermediate'=>1]]));
    }

    public function testLegacyMilestonesAreIgnoredEvenInUniverseOverrides():void
    {
        $catalog=new GameCatalog(dirname(__DIR__,2).'/config/game');$checker=new RequirementChecker($catalog);
        $base=['unlock_requirements'=>[],'levels'=>[2=>['unlock_requirements'=>['technologies'=>[['slug'=>'naval_engineering','level'=>99]]]]]];
        self::assertSame([],$checker->forTier($base,'basic',100));
    }

    public function testShipReferencesUseTheCompleteGridInEveryRank():void
    {
        $catalog=new GameCatalog(dirname(__DIR__,2).'/config/game');$checker=new RequirementChecker($catalog);
        foreach(GameCatalog::TIERS as $tier){
            $requirements=['ships'=>[['slug'=>'fighter','tier'=>$tier]]];
            self::assertNotEmpty($checker->check($requirements,[],[]));
            self::assertSame([],$checker->check($requirements,['shipyard'=>[$tier=>1]],[]));
        }
    }

    public function testShipConditionsRespectOverridesAndCanBeReusedAcrossColonies(): void
    {
        $catalog = new GameCatalog(dirname(__DIR__, 2).'/config/game');
        $checker = new RequirementChecker($catalog);
        $definitions = ['ships' => [
            'escort' => ['unlock_requirements' => ['ships' => [['slug' => 'fighter', 'tier' => 'intermediate']]]],
            'fighter' => [
                'unlock_requirements' => ['buildings' => [['slug' => 'lab', 'level' => 1]]],
                'tier_unlock_requirements' => ['intermediate' => [
                    'buildings' => [['slug' => 'lab', 'level' => 3]],
                    'technologies' => [['slug' => 'naval_engineering', 'tier' => 'intermediate', 'level' => 2]],
                ]],
            ],
        ]];
        $requirements = ['ships' => ['escort', 'escort']];
        $conditions = $checker->conditions($requirements, $definitions);
        $tech = ['naval_engineering' => ['intermediate' => 2]];
        self::assertFalse($checker->satisfied($conditions, ['lab' => 3], ['naval_engineering' => 99]));
        self::assertFalse($checker->satisfied($conditions, ['lab' => 2], $tech));
        self::assertTrue($checker->satisfied($conditions, ['lab' => 3], $tech));
        self::assertSame([
            $catalog->withTier($catalog->get('buildings', 'lab'), 'basic')['label'].' · niveau 3',
            $catalog->withTier($catalog->get('technologies', 'naval_engineering'), 'intermediate')['label'].' · niveau 2',
        ], $checker->check($requirements, [], [], definitions: $definitions));
    }

    public function testMissingBuildingDoesNotMaskShipCycle(): void
    {
        $checker = new RequirementChecker(new GameCatalog(dirname(__DIR__, 2).'/config/game'));
        $requirements = ['buildings' => [['slug' => 'lab', 'level' => 1]], 'ships' => ['fighter']];
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('fighter:basic → fighter:basic');
        $checker->conditions($requirements, ['ships' => ['fighter' => ['unlock_requirements' => $requirements]]]);
    }
}
