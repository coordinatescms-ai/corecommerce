# modules/

Тут лежать модулі. Модуль знає ядро, ядро про модуль не знає: є папка — модуль підключено, нема — ядро працює як раніше.

Структура модуля:

    modules/<Name>/module.json     {"name":"<Name>","version":"1.0.0","class":"Modules\\<Name>\\<Name>Module"}
    modules/<Name>/src/            класи, простір імен Modules\<Name>\

Вхідний клас реалізує `App\Modules\ModuleInterface` (`register()` і `boot()`) і додає себе через точки розширення ядра
(наприклад `App\Mail\MailTransportRegistry::register('code', ...)`). Модуль із помилкою пропускається й логується, магазин працює.
