<?php

Route::group([
    'middleware' => ['web', 'auth'],
    'prefix'     => 'manage/my-storage',
    'namespace'  => 'Modules\UserDrive\Http\Controllers'
], function () {
    Route::get('/', 'UserDriveController@index')->name('userdrive.index');
    Route::post('/folder', 'UserDriveController@createFolder')->name('userdrive.folder');
    Route::post('/upload', 'UserDriveController@upload')->name('userdrive.upload');
    Route::get('/download', 'UserDriveController@download')->name('userdrive.download');
    Route::post('/share', 'UserDriveController@share')->name('userdrive.share');
    Route::post('/unshare', 'UserDriveController@unshare')->name('userdrive.unshare');
    Route::post('/delete', 'UserDriveController@delete')->name('userdrive.delete');
    Route::post('/settings', 'UserDriveController@saveSettings')->name('userdrive.settings');
});
