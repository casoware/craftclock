Commit the plugin change, then run `docs/screenshots/run.sh` (needs Docker, about 3 GB of images and 2 GB of memory).
It starts a throwaway demo store, installs the plugin, rewrites the PNG files in `docs/images/` and removes the store.
`CRAFTCLOCK_DEMO_NAME` (container and network name, `craftclock-demo`) and `CRAFTCLOCK_DEMO_SUBNET` (`198.51.100.0/24`) avoid clashes on a shared host.
Look at the new images before committing them; the store data is in `setup.sh`, the shots in `capture.mjs`.
