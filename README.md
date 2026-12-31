# Machines for Paymenter

Sell whole servers from your own shop. Your customers order, pay, and look after them on the page of their service. They never see where the machine is made.

<!-- cover -->
![Machines for Paymenter: virtual servers from your own nodes](art/cover.png)
<!-- /cover -->

| Where | What it does |
|---|---|
| **Proxmox VE** 8 and 9, your own nodes | Virtual machines from your templates, containers, your own addresses, a wall around each machine |
| **Hetzner Cloud** | All kinds you can order there today, daily copies, names for addresses |
| **DigitalOcean** | All sizes, snapshots |

## What your customers can do

- Start, restart, shut down, force stop
- See the load of the processor, the memory and the network over an hour, a day or a week
- Look up the first password, set a new one, bring an SSH key
- Take snapshots and backups and go back to them, as many as you allow
- Install another system on the same address

In English, Arabic, German, French, Spanish, Russian and Chinese.

## What it takes care of

- **Never two machines for one order.** Every step is written down before it is sent. When nobody answers, it looks what happened and goes on from there.
- **Never somebody else's machine.** Each one carries a mark of your shop. Without that mark nothing is changed or deleted, even when a number is used again.
- **No sudden deletion.** When a service ends, its machine is switched off and the customer gets a letter. It is deleted days later, and on Proxmox a last copy can be kept. If the customer pays in time, everything is there again.
- **Not paid** means switched off, and nobody starts it from the shop.
- Another product or other options change cores, memory, disk and speed of the same machine. Disks never get smaller.

<!-- pictures -->
## In pictures

### Virtual servers from your own nodes

On Proxmox, Hetzner or DigitalOcean. What will be deleted stands here days before.

![The list of virtual servers](art/page.webp)

### Addresses are given out by themselves

Add a whole network at once. Each address rests a while before somebody else gets it.

![The list of addresses](art/addresses.webp)

<!-- /pictures -->

## Set it up

<!-- way -->
The short way is one press on our page [Bloxent](https://github.com/bloxent/paymenter-bloxent), or `blx shop install machines` on the command line. By hand:
<!-- /way -->

1. Put the folder `BloxentMachines` into `extensions/Servers` of your Paymenter.
2. Admin area, **Servers**, new, **Machines**. One for each cluster or account.
3. Press the button that tests the connection, then make a product that uses it.

**Proxmox.** Make a user and an API token of their own for the shop, and a pool for sold machines. The token needs rights on that pool, on the storages, the bridge and the templates. If you keep "privilege separation" on, the token needs the rights itself.
Templates need a cloud-init drive and the guest agent. The same name on several nodes counts as one system, and the node with the most memory left is taken. If the address of your node shows a warning in the browser, paste `/etc/pve/pve-root-ca.pem` into the settings: the shop always checks who it talks to.
Add your addresses under **Machines, Addresses**. Without any, machines ask your network for one. So that a machine can only use its own addresses, turn on the firewall of the data center.

**Hetzner Cloud and DigitalOcean.** An API token that may read and write, best in a project of its own. You pay them, also for machines that are switched off and wait for their deletion. You answer there for what your customers do.

The queue and the scheduler of Paymenter have to run, as for Paymenter itself.

## Product options

Name an option of Paymenter `cores`, `memory` (MB), `disk` (GB), `rate` (Mbit/s), `snapshots`, `copies`, `type` or `place`, and it wins over the number in the product.

## Tried, and not tried

This version is **0.9.0 because no real machine was sold with it yet.** It was built from the official descriptions of the three makers and tried against pretended ones: 224 checks, among them silence at every single step, and real encrypted requests with a certificate of its own on a local computer. It becomes 1.0.0 after real accounts. If you try it, begin with one cheap product.

Not in it: a screen in the browser, rescue systems, own networks between machines. A new password for a container is not possible with Proxmox, and DigitalOcean never tells one to a program: there, install the system again.

## Tests

`tests/run.sh <container>` runs them in a local Paymenter in Docker. Never on a shop with customers.

Bloxent by Zrzur. See `LICENSE`.
