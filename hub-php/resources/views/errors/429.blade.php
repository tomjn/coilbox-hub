@extends('errors.page', ['status' => 429, 'heading' => 'Too many requests', 'message' => 'You sent a lot of requests in a short time. Wait a minute, then try again.', 'retry' => true])
