# Machines for Paymenter

Sell whole servers from your own shop. Your customers order, pay, and look after them on the page of their service. They never see where the machine is made.

<!-- cover -->
![Machines for Paymenter: virtual servers from your own nodes](art/cover.png)
<!-- /cover -->

| Where | What it does |
|---|---|
| **Proxmox VE** 8 and 9, your own nodes | Virtual machines from your templates, containers, your own addresses, a wall around each machine, screen, discs, repairs |
| **VirtFusion**, your own | Your packages and systems, copies, names for addresses, firewall, screen, discs, repairs |
| **Virtualizor**, your own | Your plans and systems, snapshots, copies, discs, repairs, and the screen inside a private network |
| **Hetzner Cloud** | All kinds you can order there today, daily copies, names for addresses, firewall, screen, discs, repairs |
| **Hetzner Robot** | Whole servers of metal: ordered, installed, switched, repaired, names for addresses, cancelled for the first possible day |
| **OVHcloud** | Their VPS by the month, one snapshot, names for addresses |
| **DigitalOcean** | All sizes, snapshots, firewall |
| **Linode** (Akamai) | All sizes, daily copies, names for addresses, firewall |

## What your customers can do

Everything stands in tabs on the page of the service: **Server, Network, Backups, Screen, Repair**. A tab only shows where the maker of the machine can do it.

- Start, restart, shut down, force stop
- **See the screen of the server in the browser**, with keyboard and mouse. That also works when its network does not. A long password can be typed at one press
- **Close the server with a firewall in plain words**: press Minecraft, SSH or Web, and only that gets in. One port, a range, only from some addresses, or only from their own. It warns before somebody locks themselves out
- **Repair it**: start a small repair system, put in a disc and install any system from it
- See the load of the processor, the memory and the network over an hour, a day or a week
- Look up the first password, set a new one, bring an SSH key
- Give each address its name for mail servers
- Take snapshots and backups and go back to them, as many as you allow
- Install another system on the same address

In English, Arabic, German, French, Spanish, Russian and Chinese.

## What it takes care of

- **Never two machines for one order.** Every step is written down before it is sent. When nobody answers, it looks what happened and goes on from there.
- **Never dearer than you allow.** At OVHcloud and Hetzner Robot an order costs a whole month. So you can set a highest price: the shop asks for the real one first, and orders nothing above it.
- **Never somebody else's machine.** Each one carries a mark of your shop. Without that mark nothing is changed or deleted, even when a number is used again.
- **No sudden deletion.** When a service ends, its machine is switched off and the customer gets a letter. It is deleted days later, and on Proxmox a last copy can be kept. If the customer pays in time, everything is there again.
- **What is on the screen stays between the two.** The token of your node never reaches a browser. The shop carries the picture of a Proxmox machine itself, encrypted on both ways, without another port or program. When a service is paused, its screen closes too.
- **The firewall never opens a gap.** New doors are there before the wall is closed. What the maker did not take is not shown as if it were true.
- **Not paid** means switched off, and nobody starts it from the shop.
- Another product or other options change cores, memory, disk and speed of the same machine. Disks never get smaller.

<!-- pictures -->
## In pictures

### A whole server on the page of its service

State, load, addresses and the way in. In tabs, so that nobody has to search.

![A server with its state, load and sign-in data](art/server.webp)

### The screen of the server, in the browser

With keyboard and mouse. It also works when the network of the server does not.

![The screen of a server inside the shop](art/screen.webp)

### A firewall anybody understands

Press what you use, and only that gets in. It warns before you lock yourself out.

![The firewall of a server with its list of open doors](art/network.webp)

### Snapshots and backups

Keep the state of now, and go back to it when something went wrong.

![The snapshots and backups of a server](art/copies.webp)

### When nothing works any more

A repair system, an own disc, or everything installed again.

![The page for repairs](art/repair.webp)

### All servers in one list

From your own nodes and from rented ones. What will be deleted stands here days before.

![The list of virtual servers](art/page.webp)

### Addresses are given out by themselves

Add a whole network at once. Each address rests a while before somebody else gets it.

![The list of addresses](art/addresses.webp)

### In Arabic and on a phone

<img src="art/arabic.webp" width="66%" alt="The same page in Arabic, from right to left"> <img src="art/phone.webp" width="26%" alt="The same page on a phone">

<!-- /pictures -->

## Set it up

<!-- way -->
The short way is one press on our page [Bloxent](https://github.com/bloxent/paymenter-bloxent), or `blx shop install machines` on the command line. By hand:
<!-- /way -->

1. Put the folder `BloxentMachines` into `extensions/Servers` of your Paymenter.
2. Admin area, **Servers**, new, **Machines**. One for each cluster or account.
3. Press the button that tests the connection, then make a product that uses it.

**Proxmox.** Make a user and an API token of their own for the shop, and a pool for sold machines. The token needs rights on that pool (`VM.Console` for the screen), on the storages, the bridge and the templates. If you keep "privilege separation" on, the token needs the rights itself.
Templates need a cloud-init drive and the guest agent. The same name on several nodes counts as one system, and the node with the most memory left is taken. If the address of your node shows a warning in the browser, paste `/etc/pve/pve-root-ca.pem` into the settings: the shop always checks who it talks to.
Add your addresses under **Machines, Addresses**. Without any, machines ask your network for one. So that a machine can only use its own addresses, turn on the firewall of the data center. The firewall of your customers needs it, too.
For discs, choose a storage with ISO files in the product. What lies there can be put in by customers, so best use one of its own. For repairs, name one of them, like SystemRescue.
Each open screen keeps one process of your web server busy. In the settings you say how many there may be at once.

**VirtFusion.** An API token of your installation, and its address. Each customer of the shop gets a user of their own there. They never need to sign in there.

**Virtualizor.** An API key with its password, and the address with the port for admins, like `https://vz.example.com:4085`. Let the key in only from the address of your shop. The screen is off at first, because Virtualizor does not encrypt that line: turn it on only when shop and nodes are in one private network.

**OVHcloud.** Three keys from `api.ovh.com/createToken`: the application key, its secret and the consumer key. They need GET, POST and PUT on `/vps`, `/vps/*` and `/order/*`, DELETE on `/vps/*`, and GET on `/me` and `/me/order*`. **Each order is paid at once with the preferred way to pay of your account there, and the right of withdrawal is waived.** Without that, OVHcloud delivers later. When a service ends, the machine is switched off and ends with the month that is paid.

**Hetzner Robot.** The user and the password of the web service, from the settings of Robot. Hetzner has to allow orders over it, and takes at most 20 a day. **An order cannot be taken back, and some servers cost a fee once.** When a service ends, the server is cancelled for the first possible day and waits in the repair system, so that nobody gets in.

**Hetzner Cloud, DigitalOcean and Linode.** An API token that may read and write, best in a project of its own. You pay them, also for machines that are switched off and wait for their deletion. You answer there for what your customers do.

The queue and the scheduler of Paymenter have to run, as for Paymenter itself.

## Product options

Name an option of Paymenter `cores`, `memory` (MB), `disk` (GB), `rate` (Mbit/s), `snapshots`, `copies`, `type` or `place`, and it wins over the number in the product.

## Tried, and not tried

This version is **0.11.1 because no real machine was sold with it yet.** It was built from the official descriptions of the eight makers and tried against pretended ones: 537 checks, among them silence at every single step. The screen was tried in a real browser through a real shop with 38 more checks: every key, the mouse, long texts, a lost line, and each picture compared dot by dot with the one that was sent. The node on the other side was a pretended one. It becomes 1.0.0 after real accounts. If you try it, begin with one cheap product.

Of the description of VirtFusion, the page about names for IPv4 addresses could not be opened. That part follows the one for IPv6.

What the makers do not offer: a new password for a container on Proxmox, and any new password at DigitalOcean, OVHcloud and Hetzner Robot. There, install the system again. DigitalOcean, Linode, OVHcloud and Hetzner Robot have no screen and no discs for other programs. Virtualizor has no firewall and no names for addresses here. Servers of Hetzner Robot do not grow, and some of them cannot tell whether they are on: those can only be restarted. Linode deletes its copies by itself. Not in it yet: own networks between machines.

## Tests

`tests/run.sh <container>` runs them in a local Paymenter in Docker. Never on a shop with customers. `node tests/screen.mjs <shop> <container>` tries the screen in Chrome.

Bloxent by Zrzur. See `LICENSE`.
