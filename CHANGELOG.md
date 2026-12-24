# Changelog

## [1.1.0](https://github.com/casoware/craftclock/compare/v1.0.0...v1.1.0) (2026-12-24)


### Features

* add availability modes and stock buckets ([220a091](https://github.com/casoware/craftclock/commit/220a091ec6093f65bafc940188ed1c7f3842c6d5))
* add relative stock adjustments to the REST API ([daa20da](https://github.com/casoware/craftclock/commit/daa20da447c9e5496338242c5a27b292d0dc7d1d))
* ask with every save whether waiting customers are told ([aeda962](https://github.com/casoware/craftclock/commit/aeda96212296b4e7e234816acfd3c652077841b3))
* edit availability beside the stock fields, with a live summary and badges ([2f2be1b](https://github.com/casoware/craftclock/commit/2f2be1bcee6160c495da3cd1e5030772ca97054f))
* edit availability in the product editor and show both counts in the admin ([8bf16bf](https://github.com/casoware/craftclock/commit/8bf16bf745745e59d2d2a4ef049644fc5a9ea5f9))
* link the documentation on the Plugins screen ([1c0910c](https://github.com/casoware/craftclock/commit/1c0910cfdb255e9b291a67d2f77fdad3a2f8c1e9))
* read and write availability over the WooCommerce REST API ([fc6b879](https://github.com/casoware/craftclock/commit/fc6b8790b998cf8b568201c92e7e1760c9a07cb2))
* require PHP 8.3 ([e77e595](https://github.com/casoware/craftclock/commit/e77e59516b8e9116f6bde7dbaa3867585dc43945))
* require WooCommerce 11.3.1 ([ead7790](https://github.com/casoware/craftclock/commit/ead77901e123d9bff208c34163daa6bb234dbc67))
* show and accept the made-to-order quantity only for items that use it ([54c1672](https://github.com/casoware/craftclock/commit/54c16721405b4af9b9814c1fae7e4ea2b22e2e3f))
* show only the numbers that the chosen availability uses ([ab93ae7](https://github.com/casoware/craftclock/commit/ab93ae73f89398466a1c91d4bfb1134a834f82d1))
* use only the product tag with WooCommerce older than 11.3.1 ([fb93614](https://github.com/casoware/craftclock/commit/fb93614fe51a4998822038d7c895d09345b5076e))


### Bug Fixes

* accept unchanged REST values wherever they can be read ([5c33efb](https://github.com/casoware/craftclock/commit/5c33efb772c5670d36a7772d55db351e420b0c7e))
* ask about waiting customers in the cases that were missed ([8b78a04](https://github.com/casoware/craftclock/commit/8b78a0433a6b2e837a757f8a3b0186e0aa65923c))
* compare availability with what the checkout page itself showed ([6ca4b78](https://github.com/casoware/craftclock/commit/6ca4b78b7685f32823d3c6c9c3c051de31ea771b))
* count units once when an order is changed twice at the same moment ([bcb56fb](https://github.com/casoware/craftclock/commit/bcb56fb2d6ac13161d13b91ac94eae026d6fc862))
* decide availability again when an order line's quantity changes ([341b380](https://github.com/casoware/craftclock/commit/341b380f781a7f7532e1dd27e9f66fdd65c29b66))
* do not stop a checkout that never showed the cart ([8787dd2](https://github.com/casoware/craftclock/commit/8787dd2923fd5948a07d0d321f259420451dcd33))
* fit the bulk availability table in a 1280 px window ([7ce6577](https://github.com/casoware/craftclock/commit/7ce65774332184a7a138b37f28054d0590c88a29))
* give stock actions the new counts and use WooCommerce's note filter and group ([ef548ec](https://github.com/casoware/craftclock/commit/ef548ec78a9e18d2ffab9b412332f597ef37e67a))
* keep items with two counts limited when Manage stock is turned off ([25bcb41](https://github.com/casoware/craftclock/commit/25bcb4120c38d0ea6b1c096a868c9b12260e4315))
* keep stock adjustments correct with strict, failing or partial-unit databases ([9ab96d7](https://github.com/casoware/craftclock/commit/9ab96d7f817628c7cee1fc856df1b6b8daafd58c))
* lock the counts only while a hold is placed ([1457831](https://github.com/casoware/craftclock/commit/14578318927cf7c913d899e6327f45e31cbf35d4))
* match the editor's summary and order lines to the stock core ([c61bce2](https://github.com/casoware/craftclock/commit/c61bce237accab7be3ac6084ced0eae1368f5bfe))
* name the availability instead of stock buckets in messages ([1650432](https://github.com/casoware/craftclock/commit/1650432c1d0f0f77650748f6eb8efcf46927cfd1))
* offer updates only to sites on PHP 8.3 or newer ([fd6e77c](https://github.com/casoware/craftclock/commit/fd6e77ca045b70186e27d211e5d3a927620bbc9a))
* put items right when WooCommerce is updated to a supported version ([1ba73e5](https://github.com/casoware/craftclock/commit/1ba73e5cb927ca5a9cafe63425aca558b9662799))
* put stock status right when the plugin is activated again ([885a554](https://github.com/casoware/craftclock/commit/885a5549040ef2c0757a2a7d7254d9919abb2036))
* refuse REST writes that stop counting an item with two counts ([9d97c6e](https://github.com/casoware/craftclock/commit/9d97c6ecf33b41db421342e88058bf5bef0c1db0))
* repair items in parts and go on after a request that failed ([f40874d](https://github.com/casoware/craftclock/commit/f40874d8e4c170fcb13622740cc4d1f904953a06))
* repair items when WooCommerce becomes new enough again after a downgrade ([a69d188](https://github.com/casoware/craftclock/commit/a69d188a56fe4c5dd446a7bb0f28e76572778e95))
* return the units of a line that is added while its order is cancelled ([7f02e49](https://github.com/casoware/craftclock/commit/7f02e4927df6b66f86bf0123b80c631651c000dd))
* return units to the right count when an order is refunded while it is cancelled ([5424bcc](https://github.com/casoware/craftclock/commit/5424bcc221de153aae40a6af891680b9eb4d67a4))
* save counts from the product editor without overwriting a sale ([87d67b4](https://github.com/casoware/craftclock/commit/87d67b41067e6476dc9698e23bd3f820e992aeae))
* state the required WordPress version in update data ([265ef02](https://github.com/casoware/craftclock/commit/265ef02ad70d3edc43231889a9457e1ef1819034))
* store adjusted counts as plain numbers ([874dd4c](https://github.com/casoware/craftclock/commit/874dd4c65803826bc0738e450ea4c05777358033))
* take no units for an order that was cancelled while it was edited ([8e8e20e](https://github.com/casoware/craftclock/commit/8e8e20e09cad0511ada1e5a321a1091723bb7e62))
* turn stock management off again when the choice that needs it is left before saving ([b8ac398](https://github.com/casoware/craftclock/commit/b8ac398d8442f52ba5ad035444a59cd1a697b847))
* word the count badges as units that can be made, and warn about product-level backorders ([3e7dac1](https://github.com/casoware/craftclock/commit/3e7dac191417fe459a3cff3aef23741a9876116b))


### Documentation

* add a picture of the question about waiting customers ([32ef3a7](https://github.com/casoware/craftclock/commit/32ef3a79cd95ddf33fa0cb3931dd6fde407ebea7))
* add availability products and pictures to the screenshot run ([467e619](https://github.com/casoware/craftclock/commit/467e61967d0d92d6cc42f35da3e6d2caf4012e63))
* add pictures of availability per product ([c2ded82](https://github.com/casoware/craftclock/commit/c2ded825c5d17987c9bfb13f35465148016a5040))
* adopt the shared Casoware look ([affce64](https://github.com/casoware/craftclock/commit/affce64b6d82eaf670184e3aa52f7e761dbfe04a))
* crop the new pictures and order the demo variations ([3894f96](https://github.com/casoware/craftclock/commit/3894f96dcf1d5a07080d2a2bb6c2a3704e18bfa7))
* describe the availability classes, rules and stored names for contributors ([bdf318d](https://github.com/casoware/craftclock/commit/bdf318d78e0b4647934a37e7f110d11ff8fd6a58))
* document availability per product and the REST field ([e431e82](https://github.com/casoware/craftclock/commit/e431e82e59499cc89f1af53cbb4069c21646be98))
* explain availability settings where they apply ([6526669](https://github.com/casoware/craftclock/commit/6526669daf9dca58edea1621a5b2d6e899721a2c))
* keep code names whole in tables ([9a5eae5](https://github.com/casoware/craftclock/commit/9a5eae5ac1f4b328b96a21359d09bc6e40bc055e))
* keep the title of the editor box out of the variation picture ([4b9cc71](https://github.com/casoware/craftclock/commit/4b9cc713648ea9c28eb64db78d0b594b535e49a7))
* leave the documentation to a separate change ([038b1a3](https://github.com/casoware/craftclock/commit/038b1a3c97c093c69182a539acfa6d80be147c16))
* list the limits of the two counts ([ae508cf](https://github.com/casoware/craftclock/commit/ae508cf1d8b9f13e92c6e3dbacae3f12e1ef6fae))
* note that order line counts arrive as strings ([9d57596](https://github.com/casoware/craftclock/commit/9d57596e5d06e597e15d331186f3c5d34b341baa))
* say that checkout is not stopped for an item tagged meanwhile ([5e3da32](https://github.com/casoware/craftclock/commit/5e3da32ddd4d486292df86ae528077619dc10693))
* say when checkout is stopped and what REST accepts back ([92bb011](https://github.com/casoware/craftclock/commit/92bb0114c8367104fd1cdd873305183060407958))
* say which numbers each availability uses and what makes an order made to order ([57b4c7e](https://github.com/casoware/craftclock/commit/57b4c7e72aa5ee671e154ce6ba6ca265f87c7e82))
* tighten the variation picture ([0263fec](https://github.com/casoware/craftclock/commit/0263fec3e903dac6dad04c996beafc6cd5fb55ba))
* update pictures of the settings and the bulk table ([e3db05e](https://github.com/casoware/craftclock/commit/e3db05ef8b287cbaad457a8d8f50782a466a7a60))
* update the pictures of the editor, the bulk table and the products list ([22540b2](https://github.com/casoware/craftclock/commit/22540b25233ee6e78590d27e0b20d0312526e48a))
* warn about back-in-stock mails, and describe held units and older WooCommerce versions ([6cb3319](https://github.com/casoware/craftclock/commit/6cb3319a3c8b55005fd258e485a1d2f2d2a6521d))

## 1.0.0 (2026-12-24)


### Features

* initial public release ([c890aca](https://github.com/casoware/craftclock/commit/c890acafaea81169349d085c4b3b5021908e4738))
