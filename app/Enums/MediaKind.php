<?php

namespace App\Enums;

enum MediaKind: string
{
    case PostImage = 'post_image';
    case Avatar = 'avatar';
    case Medal = 'medal';
}
