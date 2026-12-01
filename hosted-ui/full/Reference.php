<?php
declare(strict_types=1);
namespace Horus\Ui\Frontend;

interface RemoteObject {
    public function horusReference(): array;
    public function horusAttach(string $id): void;
}

trait Reference {
    private string $horusId='';
    public function horusReference(): array {return ['$horus'=>'service','class'=>static::class,'id'=>$this->horusId];}
    public function horusAttach(string $id): void {if(!preg_match('/^[a-f0-9]{24}$/D',$id))throw new \InvalidArgumentException('BACKEND_REFERENCE');$this->horusId=$id;}
    public function __get(string $name): mixed {return Runtime::call('service.property',$this->horusReference()+['name'=>$name,'action'=>'get']);}
    public function __set(string $name,mixed $value): void {Runtime::call('service.property',$this->horusReference()+['name'=>$name,'action'=>'set','value'=>$value]);}
    public function __isset(string $name): bool {return Runtime::call('service.property',$this->horusReference()+['name'=>$name,'action'=>'isset']);}
}
