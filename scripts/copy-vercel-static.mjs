import { copyFile, mkdir, readdir } from 'node:fs/promises';
import { extname, join, resolve } from 'node:path';

const publicDirectory = resolve('public');
const outputDirectory = resolve('vercel-static');

async function copyStaticFiles(sourceDirectory, destinationDirectory) {
    await mkdir(destinationDirectory, { recursive: true });

    for (const entry of await readdir(sourceDirectory, { withFileTypes: true })) {
        if (entry.name === 'hot' || entry.isSymbolicLink()) {
            continue;
        }

        const source = join(sourceDirectory, entry.name);
        const destination = join(destinationDirectory, entry.name);

        if (entry.isDirectory()) {
            await copyStaticFiles(source, destination);
        } else if (entry.isFile() && extname(entry.name).toLowerCase() !== '.php') {
            await copyFile(source, destination);
        }
    }
}

await copyStaticFiles(publicDirectory, outputDirectory);
