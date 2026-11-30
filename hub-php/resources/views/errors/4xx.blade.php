@extends('errors.page', ['status' => $exception->getStatusCode(), 'heading' => 'The hub could not do that', 'message' => 'Something about the request was not right. Go back and try again.'])
