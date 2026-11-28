# MyTel Operation 2.2.0 verification

Test environment on November 28, 2026: Issabel 5, Rocky Linux 8.10, PHP 7.4.33 and Asterisk 20.12.0.

## Reproducing the registration problem

Two independent checks reproduced the previous behavior. With simultaneous PJSIP contacts in a separate Asterisk registrar, the previous collector exposed an arbitrary single address. In the browser controller, replacing a complete snapshot with one that omitted the old address left that address on the existing extension object. The new regression cases cover both paths.

## Interpreting the displayed address

The Contact address is the current route in Asterisk. With contact rewriting enabled, that route can reflect the address and port seen by the registrar. A separately labeled Via value comes from the handset's advertised Via header. Reachability depends on whether the PBX qualifies a contact. Registration alone cannot identify a handset's private LAN address behind NAT. [Asterisk ContactList](https://docs.asterisk.org/Asterisk_20_Documentation/API_Documentation/AMI_Events/ContactList/)

The controlled handset tests use loopback addresses, separate SIP and management ports, a separate device catalog, and a private runtime and database.

## Registration acceptance

| Isolated registrar scenario | Observed collector result |
|---|---|
| Same idle extension registers from a second loopback IP | The next snapshot changes from `127.0.0.2` to `127.0.0.3`, and a later snapshot retains the new address. |
| Two devices register simultaneously | Both bindings appear. A shared primary IP is empty when their addresses differ. Removing one leaves the remaining device. |
| Client advertises different Contact and Via addresses | With contact rewriting disabled the collector returns the advertised Contact and labels Via separately. With rewriting enabled it follows the registrar's rewritten route. |
| Dynamic chan_sip phone with qualify disabled | A registered, idle peer with AMI status **Unmonitored** kept registration while its address changed from `127.0.0.7` to `127.0.0.8`. Unregistering cleared the address. |
| Explicit unregister or registration expiry | Current contact rows and the previous IP clear. The idle extension appears unregistered. |

The [registration lab](../../../tests/registration_lab.md) describes the reproducible test and isolation. Handset audio and carrier routing were outside this registration test.

## Collection and regression checks

The registrar tests passed 18 checks for each language package. The collector requests contact details in one batch after collecting core PBX state. Startup tests exercised 100 phones, an unavailable detail action and an incomplete response. When details were unavailable, core state remained available with the basic contact information from the same request.

Both module variants passed PHP syntax checks and the contact, snapshot, call direction, operator action, queue and permission suites on PHP 7.4.33. The installer passed its 16 integration tests and the target passed the installation preflight.

A Chromium test using the bundled Ember controller and templates opened an extension, then changed its synthetic address from `192.0.2.10` to `192.0.2.21` while it stayed registered. The open inspector and directory card updated in place. Removing the contact cleared the card and the history showed both observed changes.

The release endpoint fixture passed 21 browser checks at desktop and mobile widths, including IPv6, multiple devices and keeping an open inspector current.

The overview passed 14 checks at each of 1440 and 390 pixels wide. The checks exercised the shortcuts, counters, longest waiting caller, changes drawer and address search.

Four desktop Chromium suites ran in separate fresh sessions against the populated synthetic workspace. All 83 assertions passed across call controls, registration and direction, operator shortcuts, and observer restrictions.

## Issabel web and installer

A temporary observer signed in through the normal Issabel login page. The English workspace loaded each of its five custom JavaScript modules once and returned a live snapshot. Chromium opened extension 101's inspector on desktop and displayed the connected workspace at mobile width without an uncaught JavaScript error. Extension 101 had zero current bindings during the check. The changing-address tests used the separate registrar.

Existing access controls passed normal web requests: monitoring-only permission, a separately granted transfer privilege, CSRF rejection and the authorized FOP2 entry point. The test accounts were removed. The installer made a root-only rollback backup. Digests for saved layout, user, group and membership records matched the pre-upgrade values. Asterisk, Apache and MariaDB kept their service process IDs and the PBX configuration file checksums matched.
