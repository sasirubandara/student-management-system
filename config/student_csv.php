<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Maximum CSV Upload Size
    |--------------------------------------------------------------------------
    |
    | The maximum accepted student CSV file size in kibibytes.
    | This limit applies to HTTP validation and importer preflight.
    |
    */

    'max_file_size_kib' => 2048,

    /*
    |--------------------------------------------------------------------------
    | Maximum CSV Records
    |--------------------------------------------------------------------------
    |
    | The maximum number of non-empty student records permitted
    | in a single import, excluding the CSV header.
    |
    */

    'max_records' => 5000,

    /*
    |--------------------------------------------------------------------------
    | Maximum Detailed Import Errors
    |--------------------------------------------------------------------------
    |
    | The maximum number of individual row error messages retained
    | in an import result. Total failure counts remain independent.
    |
    */

    'max_detailed_errors' => 100,

    /*
    |--------------------------------------------------------------------------
    | Maximum Detailed Error Message Size
    |--------------------------------------------------------------------------
    |
    | The maximum UTF-8 byte length of an individual retained CSV row
    | error message, including any truncation suffix.
    |
    */

    'max_error_message_bytes' => 512,

];
