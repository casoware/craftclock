# Changelog

## [1.3.1](https://github.com/casoware/craftclock/compare/v1.3.0...v1.3.1) (2026-12-31)


### Bug Fixes

* store the availability of a group on its main line only ([7c22d66](https://github.com/casoware/craftclock/commit/7c22d668e82d829551a1b9c948dd19960076ede7))

## [1.3.0](https://github.com/casoware/craftclock/compare/v1.2.0...v1.3.0) (2026-12-29)


### Features

* add an availability banner for items that are out of stock ([200badb](https://github.com/casoware/craftclock/commit/200badba5cb7ccf5dfc9c55da1367dfff14eea4f))
* offer in stock first only on the product when variations share a number ([f723dad](https://github.com/casoware/craftclock/commit/f723dad0b9653478342c9a932689b8dd7c291d3a))

## [1.2.0](https://github.com/casoware/craftclock/compare/v1.1.0...v1.2.0) (2026-12-29)


### Features

* expose resolved availability even when sold out ([0b67476](https://github.com/casoware/craftclock/commit/0b67476b9166505041a7807a6035e6ce5da566b4))


### Bug Fixes

* show no availability on the lines of parts in emails to the store ([3e6349a](https://github.com/casoware/craftclock/commit/3e6349a676b77bad04fddadd79a7e5f2c05bb44c))

## [1.1.0](https://github.com/casoware/craftclock/compare/v1.0.0...v1.1.0) (2026-12-28)


### Features

* add an availability banner for product pages ([005f51a](https://github.com/casoware/craftclock/commit/005f51a2ce5a4daf139704664e82ed93103b3b63))
* add availability modes and stock buckets ([220a091](https://github.com/casoware/craftclock/commit/220a091ec6093f65bafc940188ed1c7f3842c6d5))
* add relative stock adjustments to the REST API ([daa20da](https://github.com/casoware/craftclock/commit/daa20da447c9e5496338242c5a27b292d0dc7d1d))
* ask once about waiting customers when variations share the made-to-order quantity ([a20de14](https://github.com/casoware/craftclock/commit/a20de143362cc37d9adb53f5a03e1c91f7ea6eb2))
* ask with every save whether waiting customers are told ([aeda962](https://github.com/casoware/craftclock/commit/aeda96212296b4e7e234816acfd3c652077841b3))
* connect Back In Stock Notifier without an add-on ([84058ec](https://github.com/casoware/craftclock/commit/84058ec347a2a15ca20a2d114e10dc0e67cead5b))
* edit availability beside the stock fields, with a live summary and badges ([2f2be1b](https://github.com/casoware/craftclock/commit/2f2be1bcee6160c495da3cd1e5030772ca97054f))
* edit availability in the product editor and show both counts in the admin ([8bf16bf](https://github.com/casoware/craftclock/commit/8bf16bf745745e59d2d2a4ef049644fc5a9ea5f9))
* hide the stock text that an availability banner repeats ([0f7d165](https://github.com/casoware/craftclock/commit/0f7d165740f25c236b1d4f356d44f34f051ba6b8))
* keep one list of restock emails that wait for an answer ([8292e58](https://github.com/casoware/craftclock/commit/8292e5812a4815b5b7e54c2de2494cf8d603ec46))
* let a visible row speak for the hidden rows of its parts ([527b8b2](https://github.com/casoware/craftclock/commit/527b8b27dd8a2aaa2402b216d96e2b66d6b3bcdf))
* link the documentation on the Plugins screen ([1c0910c](https://github.com/casoware/craftclock/commit/1c0910cfdb255e9b291a67d2f77fdad3a2f8c1e9))
* move the settings to a Casoware menu above WooCommerce ([8585712](https://github.com/casoware/craftclock/commit/8585712508bead67fd809c6c528c7a89ff6d2784))
* read and write availability over the WooCommerce REST API ([fc6b879](https://github.com/casoware/craftclock/commit/fc6b8790b998cf8b568201c92e7e1760c9a07cb2))
* read, write and adjust the shared made-to-order quantity over REST ([4c9fabd](https://github.com/casoware/craftclock/commit/4c9fabd53a1a288b9d0487eca333f4d3c06698c4))
* require PHP 8.3 ([e77e595](https://github.com/casoware/craftclock/commit/e77e59516b8e9116f6bde7dbaa3867585dc43945))
* require WooCommerce 11.3.1 ([ead7790](https://github.com/casoware/craftclock/commit/ead77901e123d9bff208c34163daa6bb234dbc67))
* say which variations use the quantity of a variable product ([692be53](https://github.com/casoware/craftclock/commit/692be534d31f3cb1336dbe237b38e847c7355688))
* set up the shared made-to-order quantity in the product editor and bulk edit ([9d2fd3f](https://github.com/casoware/craftclock/commit/9d2fd3ff45fcadd0fd58e7225a2cab2055a5c539))
* share one made-to-order quantity between the variations of a product ([f6c2819](https://github.com/casoware/craftclock/commit/f6c28193c2270c0ee767ad1277ddaa44d13d2a38))
* show and accept the made-to-order quantity only for items that use it ([54c1672](https://github.com/casoware/craftclock/commit/54c16721405b4af9b9814c1fae7e4ea2b22e2e3f))
* show in the variation dropdown what is in stock ([1014f62](https://github.com/casoware/craftclock/commit/1014f62afee12ec4560842c1e0e8118362daf0fa))
* show only the numbers that the chosen availability uses ([ab93ae7](https://github.com/casoware/craftclock/commit/ab93ae73f89398466a1c91d4bfb1134a834f82d1))
* spread the settings over four tabs and show only the fields in use ([ca4eab9](https://github.com/casoware/craftclock/commit/ca4eab9bbb47c31675c547b44ad8b702aa053461))
* use only the product tag with WooCommerce older than 11.3.1 ([fb93614](https://github.com/casoware/craftclock/commit/fb93614fe51a4998822038d7c895d09345b5076e))


### Bug Fixes

* accept unchanged REST values wherever they can be read ([5c33efb](https://github.com/casoware/craftclock/commit/5c33efb772c5670d36a7772d55db351e420b0c7e))
* ask about waiting customers in the cases that were missed ([8b78a04](https://github.com/casoware/craftclock/commit/8b78a0433a6b2e837a757f8a3b0186e0aa65923c))
* ask again when the lead time has changed, and keep the quoted one ([feaa37f](https://github.com/casoware/craftclock/commit/feaa37f8d3f1d1f00c0d0ab22f401d4d22dc1af6))
* ask at checkout also when the product tag decides about an item now ([e663471](https://github.com/casoware/craftclock/commit/e6634717428e6702d6ef8299103367eb643210fb))
* change nothing without the lock, and never take or return units twice ([f9f6833](https://github.com/casoware/craftclock/commit/f9f6833978e44a9a392834973291bd40a794e686))
* check the stock again whenever an unpaid order is paid ([7eac829](https://github.com/casoware/craftclock/commit/7eac8298ad1f8ca0b9d7fa1327db90ace01701b1))
* compare availability with what the checkout page itself showed ([6ca4b78](https://github.com/casoware/craftclock/commit/6ca4b78b7685f32823d3c6c9c3c051de31ea771b))
* count units once when an order is changed twice at the same moment ([bcb56fb](https://github.com/casoware/craftclock/commit/bcb56fb2d6ac13161d13b91ac94eae026d6fc862))
* count units that are due only for the order line they were written for ([295da37](https://github.com/casoware/craftclock/commit/295da3709b8721223345c09b057497ff66487df1))
* decide availability again when an order line's quantity changes ([341b380](https://github.com/casoware/craftclock/commit/341b380f781a7f7532e1dd27e9f66fdd65c29b66))
* do later exactly what is due for each order line ([a2ce85d](https://github.com/casoware/craftclock/commit/a2ce85d9dad5969c4cbb565bcf64b7e9f47ada82))
* do not change an unpaid order when its customer looks at a page ([8d6da7e](https://github.com/casoware/craftclock/commit/8d6da7e8ca6bbacb44dd54b62288c5464060c7f6))
* do not lock anything to pay an order with only ordinary items ([d6486ae](https://github.com/casoware/craftclock/commit/d6486ae7b96b944dabff11431d863f35d6310b0a))
* do not return ordinary units twice when their order line gets another item ([9698709](https://github.com/casoware/craftclock/commit/969870935e68a4e13c5f5d42027ae7807152279c))
* do not stop a checkout that never showed the cart ([8787dd2](https://github.com/casoware/craftclock/commit/8787dd2923fd5948a07d0d321f259420451dcd33))
* do not tell other plugins about returned units without the counts ([c82d1a3](https://github.com/casoware/craftclock/commit/c82d1a300544aeead32ead5b7e104ac73bc15516))
* do not wait for items in use when an order gets another status ([9407976](https://github.com/casoware/craftclock/commit/9407976579ec48f52306520c97fc83354c6e87ac))
* do what is due for an order when its scheduled action was lost ([8d24b19](https://github.com/casoware/craftclock/commit/8d24b1954e0b264ee261c16dcb7e1951f345efa4))
* enter units again for a variation whose count was turned off ([4d891f2](https://github.com/casoware/craftclock/commit/4d891f23510db557fb2f351269d7eb3eeefae5e4))
* fit the bulk availability table in a 1280 px window ([7ce6577](https://github.com/casoware/craftclock/commit/7ce65774332184a7a138b37f28054d0590c88a29))
* give a new order the units of the shopper's older unpaid order ([a68e234](https://github.com/casoware/craftclock/commit/a68e23413e5c170c7591bacaaa120466fa84439f))
* give every line its own availability in emails to the store ([d4d1ffe](https://github.com/casoware/craftclock/commit/d4d1ffe6d4195c3c47ae82f2c32227a3f30ff556))
* give stock actions the new counts and use WooCommerce's note filter and group ([ef548ec](https://github.com/casoware/craftclock/commit/ef548ec78a9e18d2ffab9b412332f597ef37e67a))
* hide the Casoware menu from users who can open none of its entries ([1514322](https://github.com/casoware/craftclock/commit/15143224b340507902369b1e8bbc00d0abe8138b))
* hold units that are due for items without two counts, too ([eef5490](https://github.com/casoware/craftclock/commit/eef5490c9723f215743009731bc669d0f1cedb2f))
* keep a sale made while an item gets or loses its two counts, also with quick and bulk edit ([6445431](https://github.com/casoware/craftclock/commit/644543183c3c2f82259d99f1c12b5ae7cc40c7e9))
* keep an ordinary item apart from the item it replaced on an order line ([9684709](https://github.com/casoware/craftclock/commit/9684709d47266e72f33819112a90648d68377586))
* keep items with two counts limited when Manage stock is turned off ([25bcb41](https://github.com/casoware/craftclock/commit/25bcb4120c38d0ea6b1c096a868c9b12260e4315))
* keep stock adjustments correct with strict, failing or partial-unit databases ([9ab96d7](https://github.com/casoware/craftclock/commit/9ab96d7f817628c7cee1fc856df1b6b8daafd58c))
* keep the promise of order lines that have only a text ([c58c841](https://github.com/casoware/craftclock/commit/c58c84134d8681718e6d0bac99a23f0aa0556bd3))
* keep the units of an order line with the item they came from during simultaneous edits ([a288ba2](https://github.com/casoware/craftclock/commit/a288ba2fab65e3f26577ec4cc604c7980c1fcbb5))
* keep what an order says after its product is deleted for good ([8fc1cad](https://github.com/casoware/craftclock/commit/8fc1cad5e9b1ea4e4e713d8197cb4f38a62b83ad))
* let each row of a grouped product follow its own quantity ([cf4fc33](https://github.com/casoware/craftclock/commit/cf4fc339970f03a4f262f044232a159c17607389))
* let shoppers place an order whatever characters the lead time has ([ef44ba8](https://github.com/casoware/craftclock/commit/ef44ba8938a41e315adee94c02c3768d9acef8dc))
* lock the counts only while a hold is placed ([1457831](https://github.com/casoware/craftclock/commit/14578318927cf7c913d899e6327f45e31cbf35d4))
* make the default banner texts fit any made-to-order shop ([10d9411](https://github.com/casoware/craftclock/commit/10d941150a3882cc6bcc7fcc18e098ddcba47519))
* match the editor's summary and order lines to the stock core ([c61bce2](https://github.com/casoware/craftclock/commit/c61bce237accab7be3ac6084ced0eae1368f5bfe))
* name the availability instead of stock buckets in messages ([1650432](https://github.com/casoware/craftclock/commit/1650432c1d0f0f77650748f6eb8efcf46927cfd1))
* offer updates only to sites on PHP 8.3 or newer ([fd6e77c](https://github.com/casoware/craftclock/commit/fd6e77ca045b70186e27d211e5d3a927620bbc9a))
* put items right when WooCommerce is updated to a supported version ([1ba73e5](https://github.com/casoware/craftclock/commit/1ba73e5cb927ca5a9cafe63425aca558b9662799))
* put stock status right when the plugin is activated again ([885a554](https://github.com/casoware/craftclock/commit/885a5549040ef2c0757a2a7d7254d9919abb2036))
* refuse REST writes that stop counting an item with two counts ([9d97c6e](https://github.com/casoware/craftclock/commit/9d97c6ecf33b41db421342e88058bf5bef0c1db0))
* remember the ordinary lines of an order whose stock could not be taken ([9348fe5](https://github.com/casoware/craftclock/commit/9348fe5aa71176af3c5da8f1cfef2cadaab860a8))
* repair at least one item with every request ([197c8a6](https://github.com/casoware/craftclock/commit/197c8a60a949d030acce965b96a9d84017c65492))
* repair items in parts and go on after a request that failed ([f40874d](https://github.com/casoware/craftclock/commit/f40874d8e4c170fcb13622740cc4d1f904953a06))
* repair items when WooCommerce becomes new enough again after a downgrade ([a69d188](https://github.com/casoware/craftclock/commit/a69d188a56fe4c5dd446a7bb0f28e76572778e95))
* repair products with a shared made-to-order quantity only when something is wrong ([c150209](https://github.com/casoware/craftclock/commit/c150209a6622302b1985b13462072f383f3a797d))
* return the units of a line that is added while its order is cancelled ([7f02e49](https://github.com/casoware/craftclock/commit/7f02e4927df6b66f86bf0123b80c631651c000dd))
* return units of orders from before a shared number to the count they came from ([1d777f6](https://github.com/casoware/craftclock/commit/1d777f629f36126a7721153030a832a90ab95b4a))
* return units to the item they came from when an order line gets another one ([f75d33f](https://github.com/casoware/craftclock/commit/f75d33f154b3661df0de5157f062f9b2f638b9ca))
* return units to the right count when an order is refunded while it is cancelled ([5424bcc](https://github.com/casoware/craftclock/commit/5424bcc221de153aae40a6af891680b9eb4d67a4))
* return units to the right count when another plugin changes an order during WooCommerce's part ([d831be3](https://github.com/casoware/craftclock/commit/d831be3e8472fa07656545d88107d9fe0bcf000d))
* save counts from the product editor without overwriting a sale ([87d67b4](https://github.com/casoware/craftclock/commit/87d67b41067e6476dc9698e23bd3f820e992aeae))
* send stock mail for the shared number once, also when an order line is raised ([d01368c](https://github.com/casoware/craftclock/commit/d01368ca65ee95907fe528c3fa8ac6639c1754b3))
* show a message on the order screen when a line cannot be removed right now ([9366538](https://github.com/casoware/craftclock/commit/93665382d803cac7fa4ee3e0862b175da87a5b0d))
* show items that follow the tag as made to order on the product page and in the products list ([7e18dc6](https://github.com/casoware/craftclock/commit/7e18dc6c8c6d7bf6a447f7b83d962feb06113dc2))
* state the required WordPress version in update data ([265ef02](https://github.com/casoware/craftclock/commit/265ef02ad70d3edc43231889a9457e1ef1819034))
* store adjusted counts as plain numbers ([874dd4c](https://github.com/casoware/craftclock/commit/874dd4c65803826bc0738e450ea4c05777358033))
* take no units for an order that was cancelled while it was edited ([8e8e20e](https://github.com/casoware/craftclock/commit/8e8e20e09cad0511ada1e5a321a1091723bb7e62))
* take the units of an item that was put on an order line right before the payment ([529a205](https://github.com/casoware/craftclock/commit/529a2053daa1a011c4365e72b02f7ef4b0c94558))
* tell waiting customers only about the items a yes is for, and never twice ([f0a5ed1](https://github.com/casoware/craftclock/commit/f0a5ed10b19bf68c8f8710fd55a0e1f31ca8498d))
* treat an item and its hidden parts as one in the advice to order separately ([f7e81cf](https://github.com/casoware/craftclock/commit/f7e81cf47d2f790d0a836e776b7ab7de15513de5))
* turn stock management off again when the choice that needs it is left before saving ([b8ac398](https://github.com/casoware/craftclock/commit/b8ac398d8442f52ba5ad035444a59cd1a697b847))
* word the count badges as units that can be made, and warn about product-level backorders ([3e7dac1](https://github.com/casoware/craftclock/commit/3e7dac191417fe459a3cff3aef23741a9876116b))


### Documentation

* add a picture of the question about waiting customers ([32ef3a7](https://github.com/casoware/craftclock/commit/32ef3a79cd95ddf33fa0cb3931dd6fde407ebea7))
* add availability products and pictures to the screenshot run ([467e619](https://github.com/casoware/craftclock/commit/467e61967d0d92d6cc42f35da3e6d2caf4012e63))
* add images of the banner and the product page settings ([2746716](https://github.com/casoware/craftclock/commit/274671649f725151450bf158e96b2e1886332b77))
* add pictures of availability per product ([c2ded82](https://github.com/casoware/craftclock/commit/c2ded825c5d17987c9bfb13f35465148016a5040))
* adopt the shared Casoware look ([affce64](https://github.com/casoware/craftclock/commit/affce64b6d82eaf670184e3aa52f7e761dbfe04a))
* crop the new pictures and order the demo variations ([3894f96](https://github.com/casoware/craftclock/commit/3894f96dcf1d5a07080d2a2bb6c2a3704e18bfa7))
* describe the availability classes, rules and stored names for contributors ([bdf318d](https://github.com/casoware/craftclock/commit/bdf318d78e0b4647934a37e7f110d11ff8fd6a58))
* describe the menu, the settings tabs and the stock of variable products ([559f896](https://github.com/casoware/craftclock/commit/559f896cf5bffe3beacdab58528790fb9dd91aef))
* document availability per product and the REST field ([e431e82](https://github.com/casoware/craftclock/commit/e431e82e59499cc89f1af53cbb4069c21646be98))
* explain availability settings where they apply ([6526669](https://github.com/casoware/craftclock/commit/6526669daf9dca58edea1621a5b2d6e899721a2c))
* explain one made-to-order number for all variations ([694552a](https://github.com/casoware/craftclock/commit/694552aba7049d010bb3134525de9252b589f5b6))
* explain restock emails with Back In Stock Notifier ([bdfb8cb](https://github.com/casoware/craftclock/commit/bdfb8cbdd556066eb4da7733f87d5957edc3ac19))
* keep code names whole in tables ([9a5eae5](https://github.com/casoware/craftclock/commit/9a5eae5ac1f4b328b96a21359d09bc6e40bc055e))
* keep the title of the editor box out of the variation picture ([4b9cc71](https://github.com/casoware/craftclock/commit/4b9cc713648ea9c28eb64db78d0b594b535e49a7))
* leave the documentation to a separate change ([038b1a3](https://github.com/casoware/craftclock/commit/038b1a3c97c093c69182a539acfa6d80be147c16))
* list the known limits of orders and stock ([cf1d918](https://github.com/casoware/craftclock/commit/cf1d91865a132068d50a6a17a5dbc29f20f2405b))
* list the limits of the two counts ([ae508cf](https://github.com/casoware/craftclock/commit/ae508cf1d8b9f13e92c6e3dbacae3f12e1ef6fae))
* note that order line counts arrive as strings ([9d57596](https://github.com/casoware/craftclock/commit/9d57596e5d06e597e15d331186f3c5d34b341baa))
* say that a unit taken out of the count is not reserved ([c02dfbb](https://github.com/casoware/craftclock/commit/c02dfbb9926fec04062d727909fdab4219ed3225))
* say that checkout is not stopped for an item tagged meanwhile ([5e3da32](https://github.com/casoware/craftclock/commit/5e3da32ddd4d486292df86ae528077619dc10693))
* say units in stock in the example with one shared number ([becfd1a](https://github.com/casoware/craftclock/commit/becfd1aecf49ac70504d442596d42424f8983c26))
* say what to check before sharing one number ([d627488](https://github.com/casoware/craftclock/commit/d6274883c8206f5f8e161321daa7f0f87e908a0f))
* say when checkout is stopped and what REST accepts back ([92bb011](https://github.com/casoware/craftclock/commit/92bb0114c8367104fd1cdd873305183060407958))
* say which numbers each availability uses and what makes an order made to order ([57b4c7e](https://github.com/casoware/craftclock/commit/57b4c7e72aa5ee671e154ce6ba6ca265f87c7e82))
* show a shop with shelves and belts, and explain cached pages ([7795aec](https://github.com/casoware/craftclock/commit/7795aec992ffe1a7c2352f2720fc09036777db34))
* show the shared made-to-order number in pictures ([ddd50cf](https://github.com/casoware/craftclock/commit/ddd50cf2c0073f5888eb7793de0641be4ba03292))
* tighten the variation picture ([0263fec](https://github.com/casoware/craftclock/commit/0263fec3e903dac6dad04c996beafc6cd5fb55ba))
* update pictures of the settings and the bulk table ([e3db05e](https://github.com/casoware/craftclock/commit/e3db05ef8b287cbaad457a8d8f50782a466a7a60))
* update the pictures of the editor, the bulk table and the products list ([22540b2](https://github.com/casoware/craftclock/commit/22540b25233ee6e78590d27e0b20d0312526e48a))
* warn about back-in-stock mails, and describe held units and older WooCommerce versions ([6cb3319](https://github.com/casoware/craftclock/commit/6cb3319a3c8b55005fd258e485a1d2f2d2a6521d))

## 1.0.0 (2026-12-24)


### Features

* initial public release ([c890aca](https://github.com/casoware/craftclock/commit/c890acafaea81169349d085c4b3b5021908e4738))
