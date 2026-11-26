<?php

declare(strict_types=1);

// @phpcs:disable Generic.Files.LineLength 

namespace BeycanPress\CryptoPayLite\Settings;

use BeycanPress\CryptoPayLite\Helpers;
use BeycanPress\CryptoPayLite\Settings\Settings;
use BeycanPress\CryptoPayLite\Types\Network\NetworkType;

class EvmChains
{
    /**
     * The networks the payment app offers, as built into assets/js/app.min.js.
     * The server verifies payments against this list (its RPC URLs and
     * tokens), never against the network object a request sends.
     * @var array<int,array<string,mixed>>
     */
    private const NETWORKS = [
        1 => [
            'hexId' => '0x1',
            'name' => 'Ethereum',
            'rpcUrl' => 'https://ethereum-rpc.publicnode.com',
            'explorerUrl' => 'https://etherscan.io/',
            'nativeCurrency' => ['symbol' => 'ETH', 'decimals' => 18],
            'currencies' => [
                ['symbol' => 'ETH'],
                ['symbol' => 'USDT', 'address' => '0xdac17f958d2ee523a2206206994597c13d831ec7'],
                ['symbol' => 'USDC', 'address' => '0xa0b86991c6218b36c1d19d4a2e9eb0ce3606eb48'],
                ['symbol' => 'DAI', 'address' => '0x6b175474e89094c44da98b954eedeac495271d0f'],
            ],
        ],
        8453 => [
            'hexId' => '0x2105',
            'name' => 'Base',
            'rpcUrl' => 'https://base-rpc.publicnode.com',
            'explorerUrl' => 'https://basescan.org/',
            'nativeCurrency' => ['symbol' => 'ETH', 'decimals' => 18],
            'currencies' => [
                ['symbol' => 'ETH'],
                ['symbol' => 'USDT', 'address' => '0xfde4c96c8593536e31f229ea8f37b2ada2699bb2'],
                ['symbol' => 'USDC', 'address' => '0x833589fCD6eDb6E08f4c7C32D4f71b54bdA02913'],
                ['symbol' => 'DAI', 'address' => '0x50c5725949A6F0c72E6C4a641F24049A917DB0Cb'],
            ],
        ],
        56 => [
            'hexId' => '0x38',
            'name' => 'BNB Smart Chain',
            'rpcUrl' => 'https://bsc-rpc.publicnode.com',
            'explorerUrl' => 'https://bscscan.com/',
            'nativeCurrency' => ['symbol' => 'BNB', 'decimals' => 18],
            'currencies' => [
                ['symbol' => 'BNB'],
                ['symbol' => 'USDT', 'address' => '0x55d398326f99059ff775485246999027b3197955'],
                ['symbol' => 'USDC', 'address' => '0x8ac76a51cc950d9822d68b83fe1ad97b32cd580d'],
                ['symbol' => 'DAI', 'address' => '0x1af3f329e8be154074d8769d1ffa4ee058b1dbc3'],
            ],
        ],
        43114 => [
            'hexId' => '0xa86a',
            'name' => 'Avalanche C-Chain',
            'rpcUrl' => 'https://api.avax.network/ext/bc/C/rpc',
            'explorerUrl' => 'https://cchain.explorer.avax.network/',
            'nativeCurrency' => ['symbol' => 'AVAX', 'decimals' => 18],
            'currencies' => [
                ['symbol' => 'AVAX'],
                ['symbol' => 'USDT', 'address' => '0xde3a24028580884448a5397872046a019649b084'],
                ['symbol' => 'USDC', 'address' => '0xB97EF9Ef8734C71904D8002F8b6Bc66Dd9c48a6E'],
                ['symbol' => 'DAI', 'address' => '0xd586E7F844cEa2F87f50152665BCbc2C279D8d70'],
            ],
        ],
        42161 => [
            'hexId' => '0xa4b1',
            'name' => 'Arbitrum One',
            'rpcUrl' => 'https://arbitrum-one-rpc.publicnode.com',
            'explorerUrl' => 'https://arbiscan.io/',
            'nativeCurrency' => ['symbol' => 'ETH', 'decimals' => 18],
            'currencies' => [
                ['symbol' => 'ETH'],
                ['symbol' => 'USDT', 'address' => '0xFd086bC7CD5C481DCC9C85ebE478A1C0b69FCbb9'],
                ['symbol' => 'USDC', 'address' => '0xaf88d065e77c8cC2239327C5EDb3A432268e5831'],
                ['symbol' => 'ARB', 'address' => '0x912CE59144191C1204E64559FE8253a0e49E6548'],
            ],
        ],
        10 => [
            'hexId' => '0xa',
            'name' => 'Optimism',
            'rpcUrl' => 'https://optimism-rpc.publicnode.com',
            'explorerUrl' => 'https://explorer.optimism.io/',
            'nativeCurrency' => ['symbol' => 'ETH', 'decimals' => 18],
            'currencies' => [
                ['symbol' => 'ETH'],
                ['symbol' => 'USDT', 'address' => '0x94b008aa00579c1307b0ef2c499ad98a8ce58e58'],
                ['symbol' => 'USDC', 'address' => '0x0b2C639c533813f4Aa9D7837CAf62653d097Ff85'],
                ['symbol' => 'OP', 'address' => '0x4200000000000000000000000000000000000042'],
            ],
        ],
        137 => [
            'hexId' => '0x89',
            'name' => 'Polygon',
            'rpcUrl' => 'https://polygon-rpc.com/',
            'explorerUrl' => 'https://polygonscan.com/',
            'nativeCurrency' => ['symbol' => 'POL', 'decimals' => 18],
            'currencies' => [
                ['symbol' => 'POL'],
                ['symbol' => 'USDT', 'address' => '0xc2132d05d31c914a87c6611c10748aeb04b58e8f'],
                ['symbol' => 'USDC', 'address' => '0x3c499c542cEF5E3811e1192ce70d8cC03d5c3359'],
                ['symbol' => 'DAI', 'address' => '0x8f3Cf7ad23Cd3CaDbD9735AFf958023239c6A063'],
            ],
        ],
        11155111 => [
            'hexId' => '0xaa36a7',
            'mainnetId' => 1,
            'name' => 'Ethereum Sepolia Testnet',
            'rpcUrl' => 'https://ethereum-sepolia-rpc.publicnode.com',
            'explorerUrl' => 'https://sepolia.etherscan.io/',
            'nativeCurrency' => ['symbol' => 'ETH', 'decimals' => 18],
            'currencies' => [
                ['symbol' => 'ETH'],
                ['symbol' => 'USDT', 'address' => '0x419Fe9f14Ff3aA22e46ff1d03a73EdF3b70A62ED'],
                ['symbol' => 'USDC', 'address' => '0x13fA158A117b93C27c55b8216806294a0aE88b6D'],
            ],
        ],
        84532 => [
            'hexId' => '0x14a34',
            'mainnetId' => 8453,
            'name' => 'Base Sepolia Testnet',
            'rpcUrl' => 'https://sepolia.base.org',
            'explorerUrl' => 'https://sepolia.basescan.org/',
            'nativeCurrency' => ['symbol' => 'ETH', 'decimals' => 18],
            'currencies' => [
                ['symbol' => 'ETH'],
            ],
        ],
        97 => [
            'hexId' => '0x61',
            'mainnetId' => 56,
            'name' => 'BNB Smart Chain Testnet',
            'rpcUrl' => 'https://bsc-testnet.publicnode.com',
            'explorerUrl' => 'https://testnet.bscscan.com/',
            'nativeCurrency' => ['symbol' => 'BNB', 'decimals' => 18],
            'currencies' => [
                ['symbol' => 'BNB'],
                ['symbol' => 'USDT', 'address' => '0xba6670261a05b8504e8ab9c45d97a8ed42573822'],
            ],
        ],
        43113 => [
            'hexId' => '0xa869',
            'mainnetId' => 43114,
            'name' => 'Avalanche FUJI C-Chain Testnet',
            'rpcUrl' => 'https://api.avax-test.network/ext/bc/C/rpc',
            'explorerUrl' => 'https://cchain.explorer.avax-test.network',
            'nativeCurrency' => ['symbol' => 'AVAX', 'decimals' => 18],
            'currencies' => [
                ['symbol' => 'AVAX'],
                ['symbol' => 'USDT', 'address' => '0xFe143522938e253e5Feef14DB0732e9d96221D72'],
            ],
        ],
        421614 => [
            'hexId' => '0x66eee',
            'mainnetId' => 42161,
            'name' => 'Arbitrum Sepolia Testnet',
            'rpcUrl' => 'https://arbitrum-sepolia-rpc.publicnode.com',
            'explorerUrl' => 'https://sepolia.arbiscan.io/',
            'nativeCurrency' => ['symbol' => 'ETH', 'decimals' => 18],
            'currencies' => [
                ['symbol' => 'ETH'],
                ['symbol' => 'USDC', 'address' => '0x75faf114eafb1BDbe2F0316DF893fd58CE46AA4d'],
            ],
        ],
        11155420 => [
            'hexId' => '0xaa37dc',
            'mainnetId' => 10,
            'name' => 'Optimism Sepolia Testnet',
            'rpcUrl' => 'https://optimism-sepolia-rpc.publicnode.com',
            'explorerUrl' => 'https://sepolia-optimism.etherscan.io/',
            'nativeCurrency' => ['symbol' => 'ETH', 'decimals' => 18],
            'currencies' => [
                ['symbol' => 'ETH'],
                ['symbol' => 'USDC', 'address' => '0x5fd84259d66Cd46123540766Be93DFE6D43130D7'],
            ],
        ],
        80002 => [
            'hexId' => '0x13882',
            'mainnetId' => 137,
            'name' => 'Polygon Amoy Testnet',
            'rpcUrl' => 'https://rpc-amoy.polygon.technology',
            'explorerUrl' => 'https://www.oklink.com/amoy',
            'nativeCurrency' => ['symbol' => 'POL', 'decimals' => 18],
            'currencies' => [
                ['symbol' => 'POL'],
                ['symbol' => 'USDT', 'address' => '0xa02f6adc7926efebbd59fd43a84f4e0c0c91e832'],
            ],
        ],
    ];

    /**
     * @var array<int>
     */
    private static array $networkMatch = [
        1 => 11155111,
        8453 => 84532,
        56 => 97,
        43114 => 43113,
        137 => 80002,
        42161 => 421614,
        10 => 11155420,
    ];

    /**
     * The single source of truth for the network switchers. The settings fields
     * and the setup wizard are both generated from this, so they cannot drift.
     * @return array<string,array<string,mixed>>
     */
    public static function networkList(): array
    {
        return [
            'id_1'     => ['title' => esc_html('Ethereum'), 'default' => true],
            'id_8453'  => ['title' => esc_html('Base'), 'default' => true],
            'id_56'    => ['title' => esc_html('BNB Smart Chain'), 'default' => true],
            'id_43114' => ['title' => esc_html('Avalanche C-Chain'), 'default' => true],
            'id_137'   => ['title' => esc_html('Polygon'), 'default' => true],
            'id_42161' => ['title' => esc_html('Arbitrum One'), 'default' => true],
            'id_10'    => ['title' => esc_html('Optimism'), 'default' => true],
        ];
    }

    /**
     * The single source of truth for the wallet switchers.
     *
     * WalletConnect (legacy) defaults to off because Reown AppKit already covers
     * it, and its own description tells users to disable it when AppKit is on.
     * @param string|null $group only return wallets in this group
     * @return array<string,array<string,mixed>>
     */
    public static function walletList(?string $group = null): array
    {
        $wallets = [
            'metamask'     => ['title' => esc_html('MetaMask'), 'default' => true, 'group' => 'browser'],
            'trustwallet'  => ['title' => esc_html('Trust Wallet'), 'default' => true, 'group' => 'browser'],
            'bitgetwallet' => ['title' => esc_html('Bitget Wallet'), 'default' => true, 'group' => 'browser'],
            'okxwallet'    => ['title' => esc_html('Okx Wallet'), 'default' => true, 'group' => 'browser'],
            'xdefiwallet'  => ['title' => esc_html('Xdefi Wallet'), 'default' => true, 'group' => 'browser'],
            'walletconnect' => [
                'title'   => esc_html('WalletConnect (legacy)'),
                'default' => false,
                'group'   => 'legacy',
                'requiresProjectId' => true,
                'desc'    => esc_html__('If you enabled Web3Wallets, please disable it.', 'cryptopay') // @phpcs:ignore
                . CPL_BR2 .
                esc_html__('Also needs a Reown AppKit ID: it opens a WalletConnect relay session, which will not start without one.', 'cryptopay'), // @phpcs:ignore
            ],
            'web3wallets' => [
                'title'   => esc_html('Web3 Wallets (Reown AppKit - formerly Web3Modal)'),
                'default' => false,
                'group'   => 'appkit',
                'requiresProjectId' => true,
                'desc'    => esc_html__('It is a module within Reown AppKit that supports hundreds of wallets with WalletConnect support. Since all the above wallets are already supported, you can deactivate all other wallets and allow users to make transactions only through Reown AppKit.', 'cryptopay') // @phpcs:ignore
                . CPL_BR2 .
                esc_html__('Requires a Reown AppKit ID in the general settings. Without one it cannot connect, so the option stays hidden from customers rather than failing when they click it.', 'cryptopay'), // @phpcs:ignore
            ],
        ];

        if (is_null($group)) {
            return $wallets;
        }

        return array_filter($wallets, fn($wallet) => $group === $wallet['group']);
    }

    /**
     * Wallets that cannot connect without a Reown AppKit project id. Both of them
     * reach Reown's relay: AppKit builds its modal with the id, and legacy
     * WalletConnect opens a relay session with it.
     * @return array<string>
     */
    public static function walletsRequiringProjectId(): array
    {
        return array_keys(array_filter(
            self::walletList(),
            fn($wallet) => !empty($wallet['requiresProjectId'])
        ));
    }

    /**
     * @return bool
     */
    public static function hasProjectId(): bool
    {
        return '' !== trim((string) Helpers::getSetting('wcProjectId'));
    }

    /**
     * Keeps the project-id-dependent wallets honest on every settings save.
     *
     * CSF calls a field's own validate() with only that field's value, so it
     * cannot see wcProjectId; this filter gets the whole posted payload just
     * before it is written, which is the only place the two can be compared.
     * @param array<string,mixed> $data
     * @param object $csf
     * @return array<string,mixed>
     */
    public static function enforceProjectIdRequirement(array $data, object $csf): array
    {
        if (!isset($data['evmchainsWallets']) || !is_array($data['evmchainsWallets'])) {
            return $data;
        }

        if ('' !== trim((string) ($data['wcProjectId'] ?? ''))) {
            return self::enableAppKitOnNewProjectId($data, $csf);
        }

        $blocked = [];
        $wallets = self::walletList();

        foreach (self::walletsRequiringProjectId() as $key) {
            if (empty($data['evmchainsWallets'][$key])) {
                continue;
            }

            $data['evmchainsWallets'][$key] = false;
            $blocked[] = $wallets[$key]['title'];
        }

        if ([] !== $blocked) {
            // Set after the fact on purpose: CSF hands these errors to the client
            // right after this filter, so the switch flipping back is explained
            // rather than looking like the save silently failed.
            $csf->errors['evmchainsWallets'] = sprintf(
                // translators: %s: comma separated list of wallet names.
                esc_html__('%s cannot be enabled without a Reown AppKit ID, because they cannot connect without one. Enter an ID in the general settings first.', 'cryptopay'), // @phpcs:ignore
                implode(', ', $blocked)
            );
        }

        return $data;
    }

    /**
     * Anyone who goes and fetches a Reown AppKit ID wants the mobile wallets it
     * unlocks, so turn AppKit on for them rather than leaving them to hunt for
     * the switch that only just appeared.
     *
     * Deliberately only on the transition from "no id" to "id": if they later
     * switch AppKit off on purpose, that decision stands. Legacy WalletConnect is
     * never touched, since having it on alongside AppKit is the conflict its own
     * description warns about.
     * @param array<string,mixed> $data
     * @param object $csf
     * @return array<string,mixed>
     */
    private static function enableAppKitOnNewProjectId(array $data, object $csf): array
    {
        // hasProjectId() still reports the stored value here: the filter runs
        // before CSF writes the option.
        if (self::hasProjectId() || !empty($data['evmchainsWallets']['web3wallets'])) {
            return $data;
        }

        $data['evmchainsWallets']['web3wallets'] = true;

        // CSF only falls back to "Settings saved." when the notice is still empty,
        // so this replaces it rather than being overwritten.
        $csf->notice = esc_html__('Settings saved. Reown AppKit was switched on, so your customers can now pay from mobile wallets.', 'cryptopay'); // @phpcs:ignore

        return $data;
    }

    /**
     * @param array<string,array<string,mixed>> $list
     * @return array<array<string,mixed>>
     */
    private static function buildSwitcherFields(array $list): array
    {
        $fields = [];

        foreach ($list as $id => $item) {
            $field = [
                'id'      => $id,
                'title'   => $item['title'],
                'type'    => 'switcher',
                'default' => $item['default'],
            ];

            if (isset($item['desc'])) {
                $field['desc'] = $item['desc'];
            }

            // Hide the switch outright until there is an id to give it, so the
            // only way to turn it on is to first make it work. The save filter
            // still enforces this server-side; this is just the polite half.
            //
            // The fourth element marks the rule global. Without it CSF resolves
            // the controller within the field's own container only, and
            // wcProjectId lives in another section, so the rule would never match
            // and the switch would stay hidden forever.
            if (!empty($item['requiresProjectId'])) {
                $field['dependency'] = ['wcProjectId', '!=', '', true];
            }

            $fields[] = $field;
        }

        return $fields;
    }

    /**
     * @param array<string,array<string,mixed>> $list
     * @return array<string,bool>
     */
    private static function defaultsOf(array $list): array
    {
        return array_map(fn($item) => (bool) $item['default'], $list);
    }

    /**
     * CSF only writes its defaults to the database when the whole settings option
     * is still empty. Anything that writes a setting before the settings page has
     * ever been opened (the setup wizard) would therefore leave the network and
     * wallet lists absent, which reads back as "nothing is active" and breaks
     * checkout. So seed them explicitly.
     * @return void
     */
    public static function ensureDefaults(): void
    {
        if (!is_array(Settings::get('evmchainsNetworks'))) {
            Settings::update('evmchainsNetworks', self::defaultsOf(self::networkList()));
        }

        if (!is_array(Settings::get('evmchainsWallets'))) {
            Settings::update('evmchainsWallets', self::defaultsOf(self::walletList()));
        }
    }

    /**
     * @return void
     */
    public static function initSettings(): void
    {
        add_filter(
            'csf_' . Settings::getSettingKey() . '_save',
            [self::class, 'enforceProjectIdRequirement'],
            10,
            2
        );

        $proMsg = '<div style="display:flex;align-items:center">' . sprintf(esc_html__('This is a premium feature => %s', 'cryptopay'), '<a href="https://beycanpress.com/chekcout/?add-to-cart=800&utm_source=lite_version&utm_medium=plugin_settings" target="_blank" class="button" style="margin-left: 10px">' . esc_html__('Buy premium', 'cryptopay') . '</a>') . '</div><br>';

        Settings::createSection([
            'id'     => 'evmchains',
            'title'  => esc_html__('EVM settings', 'cryptopay'),
            'icon'   => 'fab fa-ethereum',
            'fields' => [
                [
                    'id'      => 'evmchainsWalletAddress',
                    'title'   => esc_html__('General wallet address', 'cryptopay'),
                    'type'    => 'text',
                    'help'    => esc_html__('The account address to which the payments will be transferred. (BEP20, ERC20, MetaMask, Trust Wallet, Binance Wallet )', 'cryptopay'),
                    'desc'    => esc_html__('This field is the public EVM address field. As you know, when you create a MetaMask or Trust Wallet wallet, your wallet address is the same on all networks. Therefore, you only need to enter a single address here. However, you can define it at a different address for each network with premium version.', 'cryptopay'),
                    'sanitize' => function ($val) {
                        return sanitize_text_field($val);
                    },
                    'validate' => function ($val) {
                        $val = sanitize_text_field($val);
                        if (empty($val)) {
                            return esc_html__('Wallet address cannot be empty.', 'cryptopay');
                        } elseif (strlen($val) < 42 || strlen($val) > 42) {
                            return esc_html__('Wallet address must consist of 42 characters.', 'cryptopay');
                        }
                    }
                ],
                [
                    'id'      => 'evmchainsBlockConfirmationCount',
                    'title'   => esc_html__('Block confirmation count', 'cryptopay'),
                    'type'    => 'number',
                    'default' => 10,
                    'sanitize' => function ($val) {
                        return absint($val);
                    }
                ],

                [
                    'id'     => 'evmchainsWallets',
                    'type'   => 'fieldset',
                    'title'  => esc_html__('Wallets', 'cryptopay'),
                    'help'   => esc_html__('Specify the wallets you want to accept payments from.', 'cryptopay'),
                    'fields' => self::buildSwitcherFields(self::walletList()),
                ],
                [
                    'id'      => 'evmchainsNetworks',
                    'title'   => esc_html__('Networks', 'cryptopay'),
                    'help'    => esc_html__('Specify the networks you want to accept payments from.', 'cryptopay'),
                    'type'    => 'fieldset',
                    'desc'    => esc_html__('Unlimited and custom network support is only available in premium. As with MetaMask, you can add any EVM network you want with its information.', 'cryptopay'),
                    'fields' => self::buildSwitcherFields(self::networkList()),
                ],
                [
                    'id'      => 'buyPremiumForCustomNetworks',
                    'title'   => esc_html__('Unlimited network and currency', 'cryptopay'),
                    'type'    => 'content',
                    'content' => esc_html__('Get the premium to get paid with unlimited EVM blockchain network and any cryptocurrency (token) you want!', 'cryptopay') . CPL_BR2 . '<a href="https://beycanpress.com/product/cryptopay-all-in-one-cryptocurrency-payments-for-wordpress/?utm_source=plugin_settings&utm_medium=evm_settings&utm_campaign=unlimited_network" target="_blank">' . esc_html__('Buy premium now', 'cryptopay') . '</a>'
                ],
                [
                    'id'      => 'evmchainsQrPayments',
                    'title'   => esc_html__('QR payments', 'cryptopay'),
                    'type'    => 'content',
                    'content' => $proMsg . esc_html__('By defining a Websocket URL for your networks, you can allow your customers to pay by transferring to your address with a QR code, without connecting a wallet.', 'cryptopay'),
                ],
                [
                    'id'      => 'evmchainsNetworkWalletAddress',
                    'title'   => esc_html__('Network-specific wallet address', 'cryptopay'),
                    'type'    => 'content',
                    'content' => $proMsg . esc_html__('Instead of a single general address, you can define a different wallet address for each blockchain network and collect the payments of each network in a separate wallet.', 'cryptopay'),
                ],
                [
                    'id'      => 'evmchainsWeb3Domain',
                    'title'   => esc_html__('Web3 domain', 'cryptopay'),
                    'type'    => 'content',
                    'content' => $proMsg . esc_html__('You can define a Web3 domain such as "beycanpress.eth" for your networks and show your domain to your customers instead of your wallet address.', 'cryptopay'),
                ]
            ]
        ]);
    }

    /**
     * @param boolean $keys
     * @return array<string,string>|array<string,bool>
     */
    public static function getWallets(bool $keys = true): array
    {
        $wallets = Helpers::getSetting('evmchainsWallets', []);
        $wallets = is_array($wallets) ? $wallets : [];

        $wallets = array_filter($wallets, function ($val) {
            return boolval($val);
        });

        // These throw on connect() without a project id, so they are dead the
        // moment a customer picks them. Never offer a wallet that cannot work.
        // This also quietly repairs sites that were shipped with AppKit on by
        // default and never had an id to give it.
        if (!self::hasProjectId()) {
            foreach (self::walletsRequiringProjectId() as $key) {
                unset($wallets[$key]);
            }
        }

        return $keys ? array_keys($wallets) : $wallets;
    }

    /**
     * @return array<int>
     */
    public static function getNetworks(): array
    {
        $networks = Settings::get('evmchainsNetworks') ?? [];
        $networks = array_keys(array_filter($networks, function ($network) {
            return boolval($network);
        }));

        $networks = array_map(function ($network) {
            return (int) explode('_', $network)[1];
        }, $networks);

        if (Helpers::getTestnetStatus()) {
            return array_map(function ($network) {
                return self::$networkMatch[$network];
            }, $networks);
        }

        return $networks;
    }

    /**
     * @param int $id
     * @return NetworkType|null an active network of this site, null otherwise
     */
    public static function getActiveNetwork(int $id): ?NetworkType
    {
        if (!isset(self::NETWORKS[$id]) || !in_array($id, self::getNetworks(), true)) {
            return null;
        }

        /** @var NetworkType */
        return NetworkType::fromArray(array_merge(self::NETWORKS[$id], [
            'id' => $id,
            'code' => 'evmchains',
        ]));
    }
}
