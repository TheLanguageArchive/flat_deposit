<?php

declare(strict_types=1);

namespace Drupal\flat_deposit\Cmdi\Creator;


/**
 * Created by PhpStorm.
 * User: danrhe
 * Date: 25/01/2018
 * Time: 10:04
 */
abstract class CmdiComponent
{

    protected $cmdiComponent;


    /**
     * CmdiComponent constructor.
     */
    public function __construct(){}

    /**
     * Creates the component writer declared by a CMDI form template.
     *
     * @throws \Drupal\flat_deposit\Cmdi\Creator\CmdiCreatorException
     *   When the template declares an unsupported component type.
     */
    public static function create(string $type): self
    {
        return match ($type) {
            'Composite' => new CmdiComposite(),
            'Leaf' => new CmdiLeaf(),
            default => throw new CmdiCreatorException("Unsupported CMDI component type: $type"),
        };
    }

    abstract public function setCmdiComponent(&$rootNewComponents, $component, $data);



    protected function convertValue($type, $value){

        switch ($type){
            // case 'date':
            //     $converted = $value;
            //     $month = (strlen($value['month']) == 2 ) ? $value['month'] : '0'. $value['month'];
            //     $day = (strlen($value['day']) == 2 ) ? $value['day'] : '0'. $value['day'];
            //     $date = $value['year'] . '-' . $month . '-' . $day;
            //     $converted = $date;
            //     break;
            default :
                $converted = $value;
        }

        return $converted;

    }

}
