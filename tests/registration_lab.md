# Opt-in PJSIP re-registration acceptance

Run this acceptance on a Linux host with the target Asterisk 20 binary, PHP CLI,
Python 3 and the `asterisk` account. It is deliberately outside routine CI:

```bash
python3 tests/registration_lab.py \
  --libs /absolute/path/control_panel_en/libs \
  --report /private/path/registration-report.json
```

On an Asterisk 20 installation that includes `chan_sip`, add `--with-sip` to
exercise a second isolated loopback listener and synthetic legacy endpoint.
It verifies a dynamic unmonitored registration, address replacement from
`127.0.0.7` to `127.0.0.8`, and explicit unregister. This is an Asterisk 20
compatibility check; it does not install or enable chan_sip on production.

The root-only report directory must already exist. The report contains synthetic
loopback addresses, source hashes and snapshot observations, never the generated
authentication secrets.

The test starts and stops a separate temporary engine. It uses independent
configuration, AstDB, spool, log and control-socket directories, with random
SIP/AMI ports bound to loopback. The only shared engine asset is the installed
read-only XML documentation tree needed by this Asterisk build. The test does
not edit production configuration, use production credentials or directory
records, place calls, or register against the production SIP listener.

`registration_collector.php` injects the isolated AMI connection and a synthetic
directory into the actual PHP collector. It preserves the source constructor's
snapshot event allowlist and runs the real snapshot methods, AMI parser and
contact normalizer. An allowlist refactor must update the adapter explicitly.

Acceptance covers:

- A current binding replacing its address from `127.0.0.2` to `127.0.0.3` while
  registration remains true, followed by steady snapshots.
- `rewrite_contact=yes` replacing a different advertised contact with the
  received loopback source address.
- Two simultaneous contacts retaining both addresses and no arbitrary primary.
- `rewrite_contact=no` preserving its advertised contact address, separately
  from the client's Via sent-by and the test socket's actual source.
- Explicit unregister, short binding expiry and removal of one of two bindings.

The [ContactList event reference](https://docs.asterisk.org/Asterisk_20_Documentation/API_Documentation/AMI_Events/ContactList/)
and [Asterisk NAT guide](https://docs.asterisk.org/Configuration/Channel-Drivers/SIP/Configuring-res_pjsip/Configuring-res_pjsip-to-work-through-NAT/)
describe the underlying data. A SIP contact address is a signaling destination;
it does not necessarily identify a handset's private LAN IP. A Via sent-by is
client-advertised metadata and must not be relabeled as the observed NAT source.
Disabled qualification also does not establish reachability or audio quality.
