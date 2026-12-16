<?php

namespace App\Support\Seo;

use App\Data\Seo\OpenGraphImageData;
use App\Models\Post;
use App\Support\Media\PostImagePresenter;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Support\Str;

final class PostOpenGraph
{
    public function __construct(
        private readonly ProjectSettingsManager $settings,
        private readonly PostImagePresenter $imagePresenter,
    ) {}

    public function title(Post $post): string
    {
        return trim((string) $post->title);
    }

    public function description(Post $post): string
    {
        $description = trim(strip_tags((string) $post->description));
        $description = trim((string) preg_replace('/\s+/', ' ', $description));

        if ($description === '') {
            return __('sharing.post_fallback_description', [
                'siteName' => $this->siteName(),
            ]);
        }

        return Str::limit($description, 160, '');
    }

    /**
     * What a search result says of the post: its own description, or — where
     * it has none — its title, so no two posts read the same; a share card
     * shows the title beside the description already (description()).
     */
    public function searchDescription(Post $post): string
    {
        $title = $this->title($post);

        if (PageMeta::description($post->description) !== null || $title === '') {
            return $this->description($post);
        }

        // A title of several lines reads as one in a search result.
        return (string) PageMeta::description(__('seo.post.description', ['title' => $title, 'site' => $this->siteName()]));
    }

    public function siteName(): string
    {
        return $this->settings->current()->siteName();
    }

    public function locale(): string
    {
        return match (app()->getLocale()) {
            'ru' => 'ru_RU',
            'bg' => 'bg_BG',
            'de' => 'de_DE',
            'es' => 'es_ES',
            'fr' => 'fr_FR',
            'it' => 'it_IT',
            'pt' => 'pt_BR',
            'tr' => 'tr_TR',
            'ja' => 'ja_JP',
            'pl' => 'pl_PL',
            'ro' => 'ro_RO',
            'el' => 'el_GR',
            'nl' => 'nl_NL',
            'hu' => 'hu_HU',
            'cs' => 'cs_CZ',
            'sk' => 'sk_SK',
            'sr' => 'sr_RS',
            'hr' => 'hr_HR',
            'sl' => 'sl_SI',
            'fi' => 'fi_FI',
            'sv' => 'sv_SE',
            'nb' => 'nb_NO',
            'da' => 'da_DK',
            'et' => 'et_EE',
            'lt' => 'lt_LT',
            'lv' => 'lv_LV',
            'uk' => 'uk_UA',
            'zh' => 'zh_CN',
            'ka' => 'ka_GE',
            'is' => 'is_IS',
            'th' => 'th_TH',
            'vi' => 'vi_VN',
            'fil' => 'fil_PH',
            'ms' => 'ms_MY',
            'cnr' => 'cnr_ME',
            'bs' => 'bs_BA',
            'mk' => 'mk_MK',
            'sq' => 'sq_AL',
            'hi' => 'hi_IN',
            'bn' => 'bn_BD',
            'id' => 'id_ID',
            'ar' => 'ar_AR',
            'ur' => 'ur_PK',
            'he' => 'he_IL',
            default => 'en_US',
        };
    }

    /**
     * Fallback chain (see PostImagePresenter::openGraph()): a dedicated
     * open_graph variant (exact 1200x630, JPEG) -> post_detail_1920 ->
     * master -> the static placeholder image. A private or missing post
     * image never reaches even the master branch — openGraph() returns null
     * before any variant lookup, so this falls straight to the placeholder,
     * same as "no image at all". See docs/architecture/media.md.
     */
    public function image(Post $post): OpenGraphImageData
    {
        $resolved = $this->imagePresenter->openGraph($post);

        if ($resolved !== null) {
            return new OpenGraphImageData(
                url: $this->absoluteUrl($resolved->url),
                mimeType: $resolved->mimeType,
                width: $resolved->width,
                height: $resolved->height,
                alt: $this->title($post),
            );
        }

        return new OpenGraphImageData(
            url: $this->absoluteAsset((string) config(
                'share.open_graph.fallback_path',
                'images/og/rateguru-post-placeholder.png',
            )),
            mimeType: (string) config('share.open_graph.fallback_mime_type', 'image/png'),
            width: (int) config('share.open_graph.width', 1200),
            height: (int) config('share.open_graph.height', 630),
            alt: $this->title($post),
        );
    }

    /** A media URL as a post's Open Graph image carries it: absolute, on APP_URL when it named no host. */
    public function absoluteUrl(string $url): string
    {
        // Case-insensitively, because a scheme is case-insensitive (RFC 3986
        // §3.1) and nothing normalises what a disk or APP_URL was configured
        // with. Matched case-sensitively, `HTTPS://host/image.jpg` fell through
        // to absoluteAsset below and came back as `APP_URL/HTTPS://host/...` —
        // a broken Open Graph image for a configuration the sharing verifier
        // accepts, and rightly accepts.
        if (Str::startsWith(Str::lower($url), ['http://', 'https://'])) {
            return $url;
        }

        if (Str::startsWith($url, '//')) {
            $scheme = parse_url((string) config('app.url'), PHP_URL_SCHEME) ?: 'https';

            return $scheme.':'.$url;
        }

        return $this->absoluteAsset($url);
    }

    private function absoluteAsset(string $path): string
    {
        return rtrim((string) config('app.url'), '/').'/'.ltrim($path, '/');
    }
}
