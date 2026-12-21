<?php

namespace App\Utils;

final class Regex
{
    const USERNAME_RULE = 'regex:/^(?=.*[a-z])(?=.*\d)[a-z\d]{8,16}$/';
    const PASSWORD_RULE = 'regex:/^(?:(?=.*[a-z])(?=.*[A-Z])(?=.*\d)|(?=.*[a-z])(?=.*[A-Z])(?=.*[\W_])|(?=.*[a-z])(?=.*\d)(?=.*[\W_])|(?=.*[A-Z])(?=.*\d)(?=.*[\W_])).{8,16}$/';
    const URL_RULE = 'regex:/^https?:\/\//';
    const CONTACT_RULE = 'regex:/^[\d-]+$/';
    const MOBILE_RULE = 'regex:/^(\d-?){9,10}\d$/';
    const PHONE_RULE = 'regex:/^(\d-?){7,10}\d$/';
    const HOUR_MINUTE = '/^([01]\d|2[0-3]):[0-5]\d$/';
    const HOUR_MINUTE_END = '/^(?!00:00$)(([01]\d|2[0-3]):[0-5]\d|24:00)$/';
    const ON_THE_HOUR = '/^([01]\d|2[0-3]):00$/';
}
