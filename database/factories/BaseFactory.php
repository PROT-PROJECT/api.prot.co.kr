<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;

abstract class BaseFactory extends Factory
{
    protected function getOrCreate($attributes = [], ?Model $parent = null)
    {
        $modelClass = $this->model;
        if ($modelClass::query()->exists()) {
            return $modelClass::query()->inRandomOrder()->first();
        }
        return parent::create($attributes, $parent);
    }

    protected function whenHas(string|array $key, mixed $arg): \Closure
    {
        return function (array $attr) use ($key, $arg) {
            if ($arg instanceof \Closure) {
                if (is_array($key)) {
                    $keys = $key;
                } else {
                    $keys = explode(',', $key);
                }
                if (count($keys) === 1) {
                    if (isset($attr[$key])) {
                        return $arg($attr[$key]);
                    }
                } else {
                    $values = $this->getValues($attr, $keys);
                    if (!empty($values)) {
                        return $arg(...$values);
                    }
                }
            } else {
                if (isset($attr[$key])) {
                    return $arg;
                }
            }

            return null;
        };
    }

    private function getValues($array, $keys): array
    {
        return array_map(fn($key) => $array[$key], $keys);
    }

    protected function fakePhoneNumber()
    {
        return $this->faker->numerify('010########');
    }

    protected function fakeTelephoneNumber()
    {
        return $this->faker->numerify('02#######');
    }
    protected function fakeCarNumber()
    {
        $prefix = mt_rand(1, 99);
        $middle = $this->faker->randomElement(['가','나','다','라','마','바','사','거','너','더','러','머','버','서']);
        $suffix = mt_rand(0, 9999);
        $suffix = str_pad($suffix, 4, '0', STR_PAD_LEFT);
        return $prefix . $middle . $suffix;
    }
    protected function fakeCarModel()
    {
        $carModels = ['아반떼', '쏘나타', 'K5', 'K7', '그랜저', '모닝', '레이', '스파크', '투싼', '싼타페'];
        return $this->faker->randomElement($carModels);
    }

    protected function isLoggedIn()
    {
        return $this->faker->boolean(50);
    }


    protected function fakeEmail()
    {
        $alphabet = chr(rand(97, 122));
        $number = rand(1, 999);

        $domains = ['naver.com', 'gmail.com', 'hanmail.net'];
        $domain = $domains[array_rand($domains)];

        return $alphabet . $number . '@' . $domain;
    }

}