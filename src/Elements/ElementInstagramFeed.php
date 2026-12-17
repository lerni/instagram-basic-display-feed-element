<?php

namespace Kraftausdruck\InstagramFeed\Elements;

use SilverStripe\Forms\TextField;
use SilverStripe\Model\ArrayData;
use SilverStripe\Core\Environment;
use SilverStripe\Forms\HeaderField;
use SilverStripe\Core\Config\Config;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Model\List\ArrayList;
use DNADesign\Elemental\Models\BaseElement;
use SilverStripe\Forms\GridField\GridField;
use Kraftausdruck\InstagramFeed\Models\InstaPost;
use Kraftausdruck\InstagramFeed\Models\InstaAuthObj;
use SilverStripe\Forms\GridField\GridFieldDetailForm;
use SilverStripe\Forms\GridField\GridFieldEditButton;
use SilverStripe\Forms\GridField\GridFieldConfig_Base;
use SilverStripe\Forms\GridField\GridFieldDataColumns;
use SilverStripe\Forms\GridField\GridFieldAddNewButton;
use SilverStripe\Forms\GridField\GridFieldDeleteAction;
use SilverStripe\Forms\GridField\GridFieldFilterHeader;
use Kraftausdruck\InstagramFeed\Control\InstaAuthController;
use Kraftausdruck\InstagramFeed\Service\InstagramApiClient;

class ElementInstagramFeed extends BaseElement
{
    private static $db = [
        'HTML' => 'HTMLText',
        'Limit' => 'Int',
    ];
    private static $has_one = [];
    private static $has_many = [];
    private static $many_many = [];

    private static $owns = [];

    private static $table_name = 'ElementInstagramFeed';

    private static $title = 'Instagram Feed Element';

    private static $icon = 'font-icon-block-instagram';

    private static $defaults = [
        'Limit' => 4,
    ];

    private static $inline_editable = false;

    public function getCMSFields()
    {
        $fields = parent::getCMSFields();

        $instaCredentials = [];

        if (Config::inst()->exists(InstaAuthController::class, 'credentials')) {
            $instaCredentials = Config::inst()->get(InstaAuthController::class, 'credentials');
        }
        $appId = Environment::getEnv('KRAFT_INSTAFEED_APP_ID') ?: ($instaCredentials['appId'] ?? null);
        $appSecret = Environment::getEnv('KRAFT_INSTAFEED_APP_SECRET') ?: ($instaCredentials['appSecret'] ?? null);

        $missing = [];
        if (!$appId) {
            $missing[] = 'appId | KRAFT_INSTAFEED_APP_ID';
        }
        if (!$appSecret) {
            $missing[] = 'appSecret | KRAFT_INSTAFEED_APP_SECRET';
        }
        if (count($missing)) {
            $missing = implode(' & ', $missing);
            $message = _t(self::class . '.APIValuesMissing', 'API: {missing} are missing.', ['missing' => $missing]);
            $fields->unshift(
                LiteralField::create(
                    'APIValuesMissing',
                    sprintf(
                        '<p class="alert alert-warning">%s</p>',
                        $message,
                    ),
                ),
            );
        }

        if ($TextEditor = $fields->dataFieldByName('HTML')) {
            $TextEditor->setTitle(_t(self::class . '.HTMLFIELDTITLE', 'Text'));
            $TextEditor->setRows(16);
        }

        if ($LimitField = $fields->dataFieldByName('Limit')) {
            $LimitField->setTitle(_t(self::class . '.LIMITFIELDTITLE', 'Limit'));
            $LimitField->setDescription(_t(self::class . '.LIMITFIELDDESCRIPTION', '0 = all | default 4'));
        }

        $verificationToken = Environment::getEnv('KRAFT_INSTAFEED_VERIFICATION_TOKEN') ?: ($instaCredentials['verificationToken'] ?? null);
        $fields->addFieldsToTab('Root.Settings', [
            HeaderField::create('InstagramAPI', 'Instagram API'),
            $redirectUriField = TextField::create('redirectUriTEXT', 'redirectUri', InstaAuthController::getAuthControllerRoute())->setReadonly(true),
            $verificationTokenField = TextField::create('verificationTokenTEXT', 'verificationToken', $verificationToken)->setReadonly(true),
        ]);

        $redirectUriField->setDescription(_t(self::class . '.REDIRECTURIFIELDDESCRIPTION', 'This URL must be deposited in the FB application!'));
        $verificationTokenField->setDescription(_t(self::class . '.VERIFICATIONTOKENFIELDDESCRIPTION', 'This token must be deposited in the FB application as the webhook verification token.'));

        $InstaAuthObjGridFieldConfig = GridFieldConfig_Base::create(20);
        $InstaAuthObjGridFieldConfig->addComponents(
            new GridFieldDeleteAction(),
            new GridFieldEditButton(),
            new GridFieldDetailForm(),
        );
        $InstaAuthObjGridFieldConfig->removeComponentsByType(GridFieldFilterHeader::class);

        // Always offered: Instagram may revoke a token before its calculated expiry.
        $client = InstagramApiClient::fromConfig();
        $scopes = (array) Config::inst()->get(InstaAuthController::class, 'scopes');

        $loginField = LiteralField::create(
            'getLoginURL',
            '<p>' . _t(self::class . '.LOGINURLDESCRIPTION', 'Generate a API token with the link below') . '</p>'
            . '<a href="' . $client->getLoginUrl($scopes) . '" target="_blank" rel="noopener" class="btn btn-primary">'
            . _t(self::class . '.LOGINURLBUTTONLABEL', 'Login with Instagram')
            . '</a>'
            . '<p class="form__field-description">' . _t(
                self::class . '.LOGINURLFIELDDESCRIPTION',
                'Use the button above to set up an auth token automatically via the OAuth flow. '
                . 'Alternatively, if no public endpoint is available (e.g. on a dev environment), '
                . 'you can generate the token manually in the Facebook app and add it directly via the grid below.',
            ) . '</p>',
        );
        $fields->addFieldToTab('Root.Settings', $loginField);

        $InstaAuthObjGridFieldConfig->addComponent(GridFieldAddNewButton::create('toolbar-header-left'));

        $gridField = GridField::create('InstaAuthObj', _t(self::class . '.INSTAGRAMAUTHTOKENTITLE', 'Instagram Auth Token - latest one \'ll be used'), InstaAuthObj::get()->sort('LastEdited DESC'), $InstaAuthObjGridFieldConfig);
        $gridField->setDescription(_t(self::class . '.INSTAGRAMAUTHTOKENDESCRIPTION', 'You\'ll retrieve a link to generate a new Token if no one is present.'));

        $InstaAuthObjGridFieldConfig->getComponentByType(GridFieldDataColumns::class)->setDisplayFields([
            'Username' => 'Username',
            'user_id' => 'User ID',
            'LastSynced' => 'Last synced',
            'LastEdited' => 'Updated',
            'LongLivedToken.LimitCharacters' => '60 days token',
        ]);

        $fields->addFieldToTab('Root.Settings', $gridField);

        $postsConfig = GridFieldConfig_Base::create(20);
        $postsConfig->addComponents(
            new GridFieldDeleteAction(),
            new GridFieldDetailForm(),
        );
        $postsGrid = GridField::create(
            'SyncedInstaPosts',
            _t(self::class . '.SYNCEDPOSTSTITLE', 'Synced Instagram Posts'),
            InstaPost::get()->filter('ParentID', 0)->sort('Timestamp DESC, SortOrder ASC'),
            $postsConfig,
        );
        $postsGrid->setDescription(_t(
            self::class . '.SYNCEDPOSTSDESCRIPTION',
            'Posts are synchronized via the CLI/BuildTask "tasks:instagram-sync" (use --purge to remove old posts).',
        ));
        $fields->addFieldToTab('Root.Posts', $postsGrid);

        return $fields;
    }

    public function getLoginURL(): string
    {
        $client = InstagramApiClient::fromConfig();
        $scopes = (array) Config::inst()->get(InstaAuthController::class, 'scopes');

        return $client->getLoginUrl($scopes);
    }

    public function getInstagramFeed(): ArrayData
    {
        $authObj = InstaAuthObj::get()->first();
        if (!$authObj || !$authObj->user_id) {
            return ArrayData::create([
                'Media' => ArrayList::create(),
                'Profile' => ArrayData::create(),
            ]);
        }

        $posts = InstaPost::get()
            ->filter([
                'ParentID' => 0,
                'InstagramUserID' => (string) $authObj->user_id,
                'HasValidMedia' => true,
            ])
            ->sort('Timestamp DESC, SortOrder ASC');

        if ((int) $this->Limit > 0) {
            $posts = $posts->limit((int) $this->Limit);
        }

        return ArrayData::create([
            'Media' => $posts,
            'Profile' => $authObj->toProfileArrayData(),
        ]);
    }

    public function getType(): string
    {
        return _t(self::class . '.NAME', 'Instagram Feed');
    }
}
