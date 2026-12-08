<?php

namespace App\Enums;

/**
 * Why a file was not taken into the sample library, or why reading it
 * failed — kept on its import, logged, and shown to the administrator as
 * message(), never as anything the provider said.
 */
enum StudioSampleImportError: string
{
    case NotConfigured = 'not_configured';
    case EmptyFile = 'empty_file';
    case FileTooLarge = 'file_too_large';
    case UnsupportedFile = 'unsupported_file';
    case FileMissing = 'file_missing';
    case UnreadableFile = 'unreadable_file';
    case PartTooDense = 'part_too_dense';
    case AuthenticationFailed = 'authentication_failed';
    case RateLimited = 'rate_limited';
    case ProviderTimeout = 'provider_timeout';
    case ProviderUnavailable = 'provider_unavailable';
    case ProviderRejected = 'provider_rejected';
    case ProviderRefused = 'provider_refused';
    case ProviderIncomplete = 'provider_incomplete';
    case InvalidProviderResponse = 'invalid_provider_response';
    case UnexpectedFailure = 'unexpected_failure';

    public function message(): string
    {
        return match ($this) {
            self::NotConfigured => 'Reading samples is not configured.',
            self::EmptyFile => 'The file is empty. Choose a file with some text in it.',
            self::FileTooLarge => 'The file is too large. Split it into smaller files and upload them.',
            self::UnsupportedFile => 'This kind of file can’t be read. Upload JSON, HTML, CSV, text, Markdown or a JPEG, PNG or WebP screenshot.',
            self::FileMissing => 'The uploaded file was gone before it could be read. Upload it again.',
            self::UnreadableFile => 'The file could not be read as text. Check that it is the file you meant, and upload it again.',
            self::PartTooDense => 'Part of this file holds more writing than can be read at once, even cut in eight. Split the file into smaller files and upload them.',
            self::AuthenticationFailed => 'OpenAI did not accept the configured API key.',
            self::RateLimited => 'OpenAI is limiting requests right now. Upload the file again in a few minutes.',
            self::ProviderTimeout => 'OpenAI did not answer in time. Upload the file again.',
            self::ProviderUnavailable => 'OpenAI could not be reached. Upload the file again later.',
            self::ProviderRejected => 'OpenAI rejected the request. Check the configured model.',
            self::ProviderRefused => 'OpenAI declined to read this file.',
            self::ProviderIncomplete => 'OpenAI’s answer was cut short: the part it read holds too much writing.',
            self::InvalidProviderResponse => 'OpenAI’s answer could not be used. Upload the file again.',
            self::UnexpectedFailure => 'Reading the file failed unexpectedly. Upload it again.',
        };
    }
}
