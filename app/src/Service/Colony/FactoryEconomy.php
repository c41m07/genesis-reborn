<?php
namespace App\Service\Colony;

/** Intègre les usines par segments entre épuisements et plafonds de stock. */
final class FactoryEconomy
{
    private const STOCK_EPSILON=1e-7;

    /** L'option de mesure ajoute les intégrales par ressource sans modifier les débits ni les stocks. */
    public static function simulate(array $baseRates,array $factories,array $stocks,array $capacities,int $elapsed,float $minimumEfficiency=0.1,bool $includeTotals=false,array $hallRoom=[]):array
    {
        if($elapsed<0||!is_finite($minimumEfficiency)||$minimumEfficiency<0||$minimumEfficiency>1)throw new \InvalidArgumentException('Paramètres de production invalides.');
        foreach($baseRates as $rate)if(!is_finite((float)$rate)||$rate<0)throw new \InvalidArgumentException('Débit de production invalide.');
        $stocks=array_map(static fn($v):float=>max(0.0,(float)$v),$stocks);$remaining=(float)$elapsed;$guard=0;
        $shared = array_fill_keys(array_keys($hallRoom), 0.0);
        $totals=[];
        if ($includeTotals) {
            foreach (['production','consumption','uncredited'] as $field) {
                $totals[$field] = array_fill_keys(array_keys($stocks),0.0);
            }
        }
        while($remaining>1e-9&&++$guard<=64){
            $stocks=self::normalizeStocks($stocks,$capacities);
            $point=self::operatingPoint($baseRates,$factories,$stocks,$capacities,$minimumEfficiency);$flows=$point['flows'];$step=$remaining;
            // Une frontière de plus termine le partage dès que le Hall est plein.
            $shareRates = self::shareRates($flows, $hallRoom);
            foreach ($shareRates as $resource => $rate) {
                $flows[$resource] -= $rate;
                if ($includeTotals) $point['consumption'][$resource] += $rate;
                $step = min($step, $hallRoom[$resource] / $rate);
            }
            foreach($flows as $resource=>$flow){$stock=$stocks[$resource]??0.0;$cap=(float)($capacities[$resource]??INF);if($flow>1e-12&&$stock<$cap-1e-9)$step=min($step,($cap-$stock)/$flow);elseif($flow< -1e-12&&$stock>1e-9){$step=min($step,$stock/-$flow);if($stock>$cap+self::STOCK_EPSILON)$step=min($step,($stock-$cap)/-$flow);}}
            if($step<=0)throw new \LogicException('La simulation de production ne progresse plus.');
            // Mesurer chaque segment réel, y compris les frontières fractionnaires de stockage.
            if ($includeTotals) {
                foreach ($totals as $field=>&$amounts) {
                    foreach ($point[$field] as $resource=>$rate) {
                        $amounts[$resource] = ($amounts[$resource]??0.0)+$rate*$step;
                    }
                }
                unset($amounts);
            }
            foreach($flows as $resource=>$flow){$cap=(float)($capacities[$resource]??INF);$stocks[$resource]=min(max($cap,$stocks[$resource]??0.0),max(0.0,($stocks[$resource]??0.0)+$flow*$step));}
            foreach ($shareRates as $resource => $rate) {
                $amount = $step >= $hallRoom[$resource] / $rate ? $hallRoom[$resource] : $step * $rate;
                $shared[$resource] += $amount;
                $hallRoom[$resource] -= $amount;
            }
            $remaining-=$step;
        }
        if($remaining>1e-9)throw new \LogicException('La simulation de production n’a pas intégré toute la durée.');
        $stocks=self::normalizeStocks($stocks,$capacities);
        $point=self::operatingPoint($baseRates,$factories,$stocks,$capacities,$minimumEfficiency);
        $result=['production'=>$point['production'],'consumption'=>$point['consumption'],'sources'=>$point['sources'],'consumption_sources'=>$point['consumption_sources'],'uncredited'=>$point['uncredited'],'stocks'=>$stocks,'rates'=>$point['flows'],'efficiency'=>$point['efficiency'],'antimatter_efficiency'=>$point['antimatter_efficiency'],'electricity_consumption'=>$point['electricity_consumption'],'hydrogen_consumption'=>$point['hydrogen_consumption']];
        $result['shared'] = $shared;
        foreach (self::shareRates($result['rates'], $hallRoom) as $resource => $rate) {
            $result['rates'][$resource] -= $rate;
            $result['consumption'][$resource] += $rate;
            $result['consumption_sources'][$resource]['guild_hall'] = $rate;
        }
        if($includeTotals) $result['totals']=$totals;
        return $result;
    }

    /** Le partage porte sur la production nette positive effectivement stockable. */
    private static function shareRates(array $flows, array $room): array
    {
        $rates = [];
        foreach ($room as $resource => $available) {
            if ($available > 0.0 && ($flows[$resource] ?? 0) > 0) {
                $rates[$resource] = $flows[$resource] / 100;
            }
        }
        return $rates;
    }

    private static function normalizeStocks(array $stocks,array $capacities):array
    {
        foreach($stocks as $resource=>&$stock){
            if($stock<self::STOCK_EPSILON)$stock=0.0;
            $capacity=(float)($capacities[$resource]??INF);
            if(abs($capacity-$stock)<=self::STOCK_EPSILON)$stock=$capacity;
        }
        unset($stock);return $stocks;
    }

    private static function operatingPoint(array $base,array $factories,array $stocks,array $capacities,float $floor):array
    {
        // Un stockage plein suspend sa production industrielle ; hydrogène et électricité alimentent encore les consommateurs locaux.
        $factories=array_values(array_filter($factories,static function(array $factory)use($stocks,$capacities):bool{
            $resource=$factory['resource'];
            return in_array($resource,['hydrogen','electricity'],true)||($stocks[$resource]??0)<($capacities[$resource]??INF)-self::STOCK_EPSILON;
        }));
        $hydrogenFull=($stocks['hydrogen']??0)>=($capacities['hydrogen']??INF)-self::STOCK_EPSILON;
        $power=max(0.0,(float)($base['electricity']??0));$nominalPower=0.0;
        foreach($factories as $factory){$nominalPower+=(float)($factory['electricity']??0);if(($factory['resource']??null)==='electricity')$power+=(float)$factory['rate'];}
        $resolve=function(float $poweredFraction)use($base,$factories,$stocks,$floor,$hydrogenFull,$capacities):array{
            $efficiency=$floor+(1-$floor)*$poweredFraction;$hydrogenBase=max(0.0,(float)($base['hydrogen']??0));$hydrogenFactory=0.0;$hydrogenNeed=0.0;
            foreach($factories as $factory){if(($factory['resource']??null)==='hydrogen')$hydrogenFactory+=(float)$factory['rate']*$efficiency;$hydrogenNeed+=(float)($factory['hydrogen']??0);}
            $hydrogenCover=($stocks['hydrogen']??0)>1e-9?1.0:($hydrogenNeed>0?min(1.0,($hydrogenBase+$hydrogenFactory)/$hydrogenNeed):1.0);
            $antimatterEfficiency=min($efficiency,$hydrogenCover);$electricUse=0.0;$hydrogenUse=0.0;$flows=$base;$production=$base;$sources=[];$consumptionSources=[];
            foreach($base as $resource=>$rate) $sources[$resource]['base']=(float)$rate;
            foreach($factories as $factory){
                $resource=$factory['resource'];$factor=$resource==='antimatter'?$antimatterEfficiency:($resource==='electricity'?1.0:$efficiency);
                if($resource==='hydrogen'&&$hydrogenFull&&$hydrogenFactory>0)$factor*=min(1.0,max(0.0,$hydrogenNeed*$antimatterEfficiency-$hydrogenBase)/$hydrogenFactory);
                $output=(float)$factory['rate']*$factor;
                $flows[$resource]=($flows[$resource]??0.0)+$output;
                $production[$resource]=($production[$resource]??0.0)+$output;
                $source=$factory['slug']??$resource;
                $sources[$resource][$source]=($sources[$resource][$source]??0.0)+$output;
                $draw=(float)($factory['electricity']??0);
                if($resource==='antimatter')$draw*=max(0.0,min(1.0,($factor-$floor)/max(1e-9,1-$floor)));else $draw*=$poweredFraction;
                if($resource==='hydrogen'&&$hydrogenFull&&$efficiency>0)$draw*=$factor/$efficiency;
                $electricUse+=$draw;
                $consumptionSources['electricity'][$source]=($consumptionSources['electricity'][$source]??0.0)+$draw;
                if($resource==='antimatter') {
                    $hydrogenDraw=(float)($factory['hydrogen']??0)*$factor;$hydrogenUse+=$hydrogenDraw;
                    $consumptionSources['hydrogen'][$source]=($consumptionSources['hydrogen'][$source]??0.0)+$hydrogenDraw;
                }
            }
            $flows['electricity']=($flows['electricity']??0.0)-$electricUse;$flows['hydrogen']=($flows['hydrogen']??0.0)-$hydrogenUse;
            $uncredited=[];$consumption=array_fill_keys(array_keys($flows),0.0);$consumption['electricity']=$electricUse;$consumption['hydrogen']=$hydrogenUse;
            $beforeCaps=$flows;
            foreach($flows as $resource=>&$flow)if(($stocks[$resource]??0)>=($capacities[$resource]??INF)-self::STOCK_EPSILON)$flow=min(0.0,(float)$flow);
            unset($flow);
            foreach($flows as $resource=>$flow) $uncredited[$resource]=max(0.0,$beforeCaps[$resource]-$flow);
            return ['production'=>$production,'consumption'=>$consumption,'sources'=>$sources,'consumption_sources'=>$consumptionSources,'uncredited'=>$uncredited,'flows'=>$flows,'electricity_consumption'=>$electricUse,'hydrogen_consumption'=>$hydrogenUse,'efficiency'=>$efficiency,'antimatter_efficiency'=>$antimatterEfficiency];
        };
        $x=1.0;if(($stocks['electricity']??0.0)<=1e-9&&$nominalPower>0){$full=$resolve(1.0);if($full['electricity_consumption']>$power+1e-12){$low=0.0;$high=1.0;for($i=0;$i<48;++$i){$mid=($low+$high)/2;if($resolve($mid)['electricity_consumption']<=$power)$low=$mid;else $high=$mid;}$x=$low;}}
        return $resolve($x);
    }
}
