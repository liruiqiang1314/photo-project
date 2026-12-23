<?php

use App\Http\Controllers\AlbumController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\PeopleController;
use App\Http\Controllers\TimelineController;
use App\Http\Controllers\UploadController;
use Illuminate\Support\Facades\Route;

// 公开
Route::get('/', fn () => redirect()->route('vr'));
Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1')->name('login.attempt');

// 私有（全站登录后才能访问）
Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    Route::get('/vr', [AlbumController::class, 'vr'])->name('vr');                       // 默认入口：全景漫游
    Route::get('/timeline', [TimelineController::class, 'index'])->name('timeline');      // 管理入口：时间线
    Route::get('/people', [PeopleController::class, 'index'])->name('people');
    Route::get('/people/{person}', [PeopleController::class, 'show'])->name('people.show');
    Route::patch('/people/{person}/rename', [PeopleController::class, 'rename'])->name('people.rename');
    Route::get('/upload', [UploadController::class, 'page'])->name('upload.page');

    // 相册阅读器
    Route::get('/albums/{type}/{key}', [AlbumController::class, 'show'])->name('albums.show');

    // 批量上传（分片 / 断点续传 / 去重）
    Route::post('/uploads/init', [UploadController::class, 'init'])->name('uploads.init');
    Route::get('/uploads/{session}/status', [UploadController::class, 'status'])->name('uploads.status');
    Route::put('/uploads/{session}/chunk/{index}', [UploadController::class, 'chunk'])->name('uploads.chunk');
    Route::post('/uploads/{session}/complete', [UploadController::class, 'complete'])->name('uploads.complete');

    // 媒体详情 / 备注 / 文件流（Range）
    Route::get('/media/{media}', [MediaController::class, 'show'])->name('media.show');
    Route::get('/media/{media}/note', [MediaController::class, 'noteJson'])->name('media.note.json');
    Route::post('/media/{media}/note', [MediaController::class, 'noteStore'])->name('media.note.store');
    Route::get('/media/{media}/file', [MediaController::class, 'file'])->name('media.file');
    Route::get('/media/{media}/thumb', [MediaController::class, 'thumb'])->name('media.thumb');
    Route::get('/frames/{frame}/thumb', [MediaController::class, 'frameThumb'])->name('frame.thumb');
    Route::get('/faces/{face}/thumb', [MediaController::class, 'faceThumb'])->name('face.thumb');
});
