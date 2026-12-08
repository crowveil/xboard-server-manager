<?php

use Illuminate\Support\Facades\Route;
use Plugin\ServerManager\Controllers\AdminController;

Route::prefix('api/v1/server-manager/admin')
  ->middleware('admin')
  ->group(function () {
      Route::match(['get', 'put'], 'location-order', [AdminController::class, 'locationOrder']);
      Route::get('locations', [AdminController::class, 'locations']);
      Route::post('locations', [AdminController::class, 'createLocation']);
      Route::get('locations/{id}', [AdminController::class, 'location']);
      Route::patch('locations/{id}', [AdminController::class, 'patchLocation']);
      Route::post('locations/{id}/switch', [AdminController::class, 'switchLocation']);
      Route::post('locations/{id}/deploy', [AdminController::class, 'deployLocation']);
      Route::post('locations/{id}/runtime-profile', [AdminController::class, 'runtimeProfile']);
      Route::post('node-plans/preview', [AdminController::class, 'previewNodePlan']);
      Route::post('locations/{id}/reconnect', [AdminController::class, 'reconnect']);
      Route::patch('carriers/{id}/configuration', [AdminController::class, 'editCarrier']);
      Route::post('carriers/{id}/remove-registration', [AdminController::class, 'removeRegistration']);
      Route::get('carriers', [AdminController::class, 'carriers']);
      Route::post('carriers/upgrade-all', [AdminController::class, 'upgradeAll']);
      foreach (['entry', 'trust', 'cleanup', 'upgrade'] as $method) {
          Route::post('carriers/{id}/' . $method, [AdminController::class, $method]);
      }
      Route::get('providers/narwhal/plans', [AdminController::class, 'plans']);
      Route::post('providers/narwhal/plans/{id}/quote', [AdminController::class, 'couponQuote']);
      Route::get('providers/narwhal/speedtest/nodes', [AdminController::class, 'speedTestNodes']);
      Route::post('providers/narwhal/machines/{id}/test-speed', [AdminController::class, 'testSpeed'])->whereUuid('id');
      Route::match(['get', 'patch'], 'control-settings', [AdminController::class, 'controlSettings']);
      Route::get('operations', [AdminController::class, 'operations']);
      Route::get('operations/{id}', [AdminController::class, 'operation']);
      Route::post('operations/{id}/retry', [AdminController::class, 'retry']);
      foreach (
          [
            'session',
            'state',
            'logs',
            'diagnostics',
            'nodeSources',
            'nodeMachines',
            'nodeTemplate',
            'certificateDetails',
          ] as $method
      ) {
          Route::get($method, [AdminController::class, $method]);
      }
      foreach (['probe', 'debug'] as $method) {
          Route::post($method, [AdminController::class, $method]);
      }
      foreach (
          [
            'certificateSettings',
            'certificateSave',
            'certificateDelete',
            'certificatePreview',
            'certificateRefresh',
            'certificateBind',
          ] as $method
      ) {
          Route::post($method, [AdminController::class, $method]);
      }
      Route::post('node-templates/save', [AdminController::class, 'saveNodeTemplate']);
      Route::post('node-templates/delete', [AdminController::class, 'deleteNodeTemplate']);
      Route::post('nodes/import', [AdminController::class, 'nodeImport']);
      Route::post('logs/export', [AdminController::class, 'exportLogs']);
      Route::post('templates/save', [AdminController::class, 'saveTemplate']);
      Route::post('templates/delete', [AdminController::class, 'deleteTemplate']);
  });
