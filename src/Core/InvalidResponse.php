<?php

namespace NewMeetings\Core;

/**
 * The root server answered with valid JSON, but not in the shape the Semantic API documents
 * (for example a wrapped {"data": [...]} envelope where a bare array is expected).
 *
 * It is an ApiException, so a refresh treats it like any other failed call.
 */
class InvalidResponse extends ApiException
{
}
